<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Costs\Domain\ImagePricing;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Creative\Domain\ImageRefused;
use App\Modules\Creative\Infrastructure\ImageReservation;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Policy\Application\BillableExecutionPolicy;
use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The preflight of an image tool call (docs/API-CONTRACTS.md, "Image tools"): Laravel decides whether the
 * Images API may be called at all, with its own estimate, the step's and the run's image budgets and the
 * client's approved assets. The agent service's own checks are advisory (docs/TOOL-PERMISSIONS.md rule 3).
 */
final readonly class AuthorizeImageCall
{
    public const URL_TTL_SECONDS = 120;

    public function __construct(private BillableExecutionPolicy $billing, private ImageBudgets $budgets, private EmergencyStop $stop) {}

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function handle(CapabilityClaims $claims, array $in): array
    {
        // M1: the stop is checked here, not only through the step's pause: a new image call is new spend.
        if ($this->stop->activeFor($claims->clientId?->value) !== null) {
            throw new ImageRefused('ai_paused', 409, 'The emergency stop is on; no image is generated until the owner resumes. Nothing was reserved.');
        }
        try {
            $this->billing->assertEnabled('openai');
        } catch (InvalidArgumentException) {
            throw new ImageRefused('not_configured', 409, 'Image generation is in labelled test mode: separately billed OpenAI execution is not enabled (ORBIT_EXECUTION_MODE=api and ORBIT_BILLABLE_OPENAI_ENABLED=true). No image was generated.');
        }
        $step = self::runningStep($claims);
        $operation = (string) $in['operation'];
        $model = (string) $in['model'];
        $size = (string) $in['size'];
        $quality = (string) $in['quality'];
        $n = (int) $in['n'];
        /** @var list<string> $imageIds */
        $imageIds = array_values(array_map('strtolower', (array) ($in['reference_asset_ids'] ?? [])));
        $maskId = isset($in['mask_asset_id']) ? strtolower((string) $in['mask_asset_id']) : null;

        try {
            ImagePricing::assertModel($model);
            ImagePricing::parseSize($size);
            $estimate = ImagePricing::estimate($model, $operation, $size, $quality, $n, (int) $in['prompt_chars'], count($imageIds));
        } catch (InvalidArgumentException $e) {
            throw new ImageRefused('invalid_input', 422, $e->getMessage());
        }
        if ($operation === 'image.generate' && ($imageIds !== [] || $maskId !== null)) {
            throw new ImageRefused('invalid_input', 422, 'image.generate takes no input image or mask; use image.edit.');
        }
        if ($operation === 'image.edit' && ($imageIds === [] || count($imageIds) > 16 || count($imageIds) !== count(array_unique($imageIds)))) {
            throw new ImageRefused('invalid_input', 422, 'image.edit needs 1 to 16 distinct image assets.');
        }
        if ($maskId !== null && $imageIds === []) {
            throw new ImageRefused('invalid_input', 422, 'A mask needs an image to apply to.');
        }

        $references = $this->references($claims, $step, $imageIds, $maskId);

        $key = isset($in['idempotency_key']) ? (string) $in['idempotency_key'] : 'auth:'.Str::uuid7();

        // The check and the reservation are one transaction under the run's image-budget lock (the same pattern as
        // EnforceStepBudget), so parallel authorizations see each other's reserved estimates and cannot overshoot.
        return DB::transaction(function () use ($claims, $step, $key, $estimate, $references): array {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ["image-budget:run:{$step->run_id}"]);
            $existing = ImageReservation::query()->where('idempotency_key', $key)->first();
            if ($existing instanceof ImageReservation && $existing->step_id !== $step->id) {
                throw new ImageRefused('idempotency_conflict', 409, 'This idempotency key belongs to another step.');
            }
            if ($existing instanceof ImageReservation && $existing->status === 'settled') {
                throw new ImageRefused('already_recorded', 409, 'This call was already recorded; a new call needs a new idempotency key.');
            }

            $b = $this->budgets->state($step);
            // A live reservation of this very key is counted once: it is the one being asked for again.
            $own = $existing instanceof ImageReservation && $existing->status === 'reserved' && $existing->expires_at->isFuture() ? Usd::of($existing->estimate_usd) : Usd::zero();
            $stepRemaining = $b['step_limit']->minusFloorZero($b['step_spent'])->minusFloorZero($b['step_reserved']->minusFloorZero($own));
            $runRemaining = $b['run_limit']->minusFloorZero($b['run_spent'])->minusFloorZero($b['run_reserved']->minusFloorZero($own));
            foreach ([['step', $stepRemaining, $b['step_limit'], $b['step_spent'], $b['step_reserved']], ['run', $runRemaining, $b['run_limit'], $b['run_spent'], $b['run_reserved']]] as [$scope, $remaining, $limit, $spent, $reserved]) {
                if ($estimate->greaterThan($remaining)) {
                    throw new ImageRefused('budget_exceeded', 409, "The {$scope} image budget ({$limit} USD, {$spent} USD spent, {$reserved} USD reserved by calls in flight) does not cover this call (estimate {$estimate} USD). Nothing was generated.", ['scope' => $scope, 'limit_usd' => (string) $limit, 'spent_usd' => (string) $spent, 'reserved_usd' => (string) $reserved, 'estimate_usd' => (string) $estimate]);
                }
            }

            $now = CarbonImmutable::now();
            $fields = ['estimate_usd' => (string) $estimate, 'status' => 'reserved', 'expires_at' => $now->addSeconds((int) config('orbit.images.reservation_ttl_seconds'))];
            if ($existing instanceof ImageReservation) {
                $existing->forceFill($fields)->save();
            } else {
                ImageReservation::query()->create(['client_id' => $claims->clientId?->value, 'run_id' => $step->run_id, 'step_id' => $step->id, 'idempotency_key' => $key, 'created_at' => $now] + $fields);
            }

            return [
                'authorized' => true,
                'estimate_usd' => (string) $estimate,
                'step_remaining_usd' => (string) $stepRemaining,
                'run_remaining_usd' => (string) $runRemaining,
                'reserved' => true,
                'reservation_expires_at' => $fields['expires_at']->toIso8601ZuluString(),
                'references' => $references,
            ];
        });
    }

    /** Frees the reservation of a call that will not be recorded (provider refused it, nothing was billed). */
    public function release(CapabilityClaims $claims, string $key): bool
    {
        $step = self::runningStep($claims);

        return DB::transaction(function () use ($step, $key): bool {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ["image-budget:run:{$step->run_id}"]);
            $row = ImageReservation::query()->where('idempotency_key', $key)->where('step_id', $step->id)->where('status', 'reserved')->first();
            if (! $row instanceof ImageReservation) {
                return false;
            }
            $row->forceFill(['status' => 'released', 'settled_at' => CarbonImmutable::now()])->save();

            return true;
        });
    }

    public static function runningStep(CapabilityClaims $claims): RunStep
    {
        if ($claims->stepId === null || $claims->clientId === null) {
            throw new ImageRefused('forbidden', 403, 'Image tools need a step token for a client.');
        }
        $step = RunStep::query()->find($claims->stepId);
        if (! $step instanceof RunStep || $step->status !== 'running') {
            throw new ImageRefused('step_not_running', 409, 'The step is not running.');
        }

        return $step;
    }

    /**
     * @param  list<string>  $imageIds
     * @return list<array<string, mixed>>
     */
    private function references(CapabilityClaims $claims, RunStep $step, array $imageIds, ?string $maskId): array
    {
        $want = $maskId === null ? $imageIds : [...$imageIds, $maskId];
        if ($want === []) {
            return [];
        }
        // RLS limits this to the token's client; the explicit checks keep the answer precise.
        $rows = ClientAsset::query()->whereIn('id', $want)->where('kind', 'image')->where('status', 'approved')->get()->keyBy(fn (ClientAsset $a): string => (string) $a->getKey());
        $out = [];
        foreach ($want as $id) {
            $a = $rows->get($id);
            if (! $a instanceof ClientAsset || $a->getAttribute('client_id') !== $claims->clientId?->value) {
                throw new ImageRefused('asset_not_found', 404, "Asset {$id} is not an approved image asset of this client.");
            }
            $out[] = [
                'asset_id' => $id,
                'role' => $id === $maskId ? 'mask' : 'image',
                'url' => URL::temporarySignedRoute('internal.images.reference', CarbonImmutable::now()->addSeconds(self::URL_TTL_SECONDS), ['asset' => $id, 'step' => $step->id], absolute: false),
                'sha256' => (string) $a->getAttribute('sha256'),
                'mime' => (string) $a->getAttribute('mime'),
                'width' => (int) $a->getAttribute('width'),
                'height' => (int) $a->getAttribute('height'),
                'byte_length' => (int) $a->getAttribute('byte_length'),
                'expires_at' => CarbonImmutable::now()->addSeconds(self::URL_TTL_SECONDS)->toIso8601ZuluString(),
            ];
        }
        if ($maskId !== null) {
            $first = $out[0];
            $mask = $out[count($out) - 1];
            if ($first['width'] !== $mask['width'] || $first['height'] !== $mask['height']) {
                throw new ImageRefused('invalid_input', 422, 'The mask must have the same dimensions as the first image.');
            }
        }

        return $out;
    }
}
