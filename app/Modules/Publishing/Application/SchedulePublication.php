<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Application;

use App\Modules\Approvals\Infrastructure\ExternalApproval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Events\Domain\EventType;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates the publication of an approved artifact for one platform account (W9 "schedule" step) and
 * puts it behind its gate: a standing policy with room for it, or a pending approval row. Nothing
 * here calls a platform. One publication exists per artifact version and platform; a repeat returns it.
 */
final readonly class SchedulePublication
{
    public const ARTIFACT_KINDS = ['graphic', 'carousel', 'copy', 'script', 'storyboard'];

    /** @var array<string, array{min: int, max: int, kind: string|null}> media rules by format */
    private const MEDIA = [
        'image' => ['min' => 1, 'max' => 1, 'kind' => 'image'], 'carousel' => ['min' => 2, 'max' => 10, 'kind' => null],
        'reel' => ['min' => 1, 'max' => 1, 'kind' => 'video'], 'story' => ['min' => 1, 'max' => 1, 'kind' => null],
        'photo' => ['min' => 1, 'max' => 1, 'kind' => 'image'], 'text' => ['min' => 0, 'max' => 0, 'kind' => null],
        'video' => ['min' => 1, 'max' => 1, 'kind' => 'video'],
    ];

    public function __construct(private DatabaseScope $scope, private AdapterRegistry $adapters, private StandingPolicies $policies, private PublishEvents $events) {}

    /**
     * @param  list<array{url: string, kind: string}>  $media
     *
     * @throws Refusal
     */
    public function handle(string $clientId, ?string $userId, string $artifactId, string $accountId, string $format, string $caption, array $media, CarbonImmutable $scheduledFor, ?string $workItemId, ?string $roleActor = null, ?string $runId = null, ?string $stepId = null): Publication
    {
        $actor = $userId !== null ? "user:{$userId}" : ($roleActor ?? 'system');

        return $this->scope->runAsOwner(fn (): Publication => DB::transaction(function () use ($clientId, $userId, $actor, $artifactId, $accountId, $format, $caption, $media, $scheduledFor, $workItemId, $runId, $stepId): Publication {
            $artifact = Artifact::query()->where('client_id', $clientId)->find($artifactId);
            if (! $artifact instanceof Artifact || $artifact->status !== 'approved' || ! in_array($artifact->kind, self::ARTIFACT_KINDS, true)) {
                throw new Refusal('artifact_not_approved', 'Only an approved artifact can be scheduled for publishing.', 422);
            }
            $account = ConnectedAccount::query()->where('client_id', $clientId)->find($accountId);
            if (! $account instanceof ConnectedAccount || $account->status !== 'connected') {
                throw new Refusal('account_not_found', 'That account is not connected for this client.', 422);
            }
            $platform = $account->platformEnum();
            if ($platform->isAds()) {
                throw new Refusal('format_not_supported', 'An advertising account cannot publish posts.', 422);
            }
            $adapter = $this->adapters->for($platform);
            $rule = self::MEDIA[$format] ?? null;
            if ($rule === null || ! in_array($format, $adapter->formats(), true)) {
                throw new Refusal('format_not_supported', "{$platform->label()} cannot publish the format {$format}.", 422);
            }
            if (count($media) < $rule['min'] || count($media) > $rule['max'] || ($rule['kind'] !== null && array_filter($media, fn (array $m): bool => $m['kind'] !== $rule['kind']) !== [])) {
                throw new Refusal('format_not_supported', "The format {$format} needs {$rule['min']} to {$rule['max']} media items".($rule['kind'] === null ? '.' : " of kind {$rule['kind']}."), 422);
            }
            $adapter->assertSchedulable($format, $scheduledFor, CarbonImmutable::now());
            if ($workItemId !== null && ! WorkItem::query()->where('client_id', $clientId)->whereKey($workItemId)->exists()) {
                throw new Refusal('work_item_not_found', 'That calendar item does not exist for this client.', 422);
            }

            $key = hash('sha256', "{$artifact->id}:{$platform->value}");
            $existing = Publication::query()->where('idempotency_key', $key)->first();
            if ($existing instanceof Publication) {
                return $existing;
            }

            $id = (string) Str::uuid7();
            $covering = $this->policies->covering($clientId, $platform->value, $scheduledFor);
            $approvalId = null;
            if ($covering['policy'] === null) {
                $approvalId = (string) Str::uuid7();
                ExternalApproval::query()->create(['id' => $approvalId, 'client_id' => $clientId, 'kind' => 'publish', 'subject_type' => 'publication', 'subject_id' => $id, 'status' => 'pending', 'requested_by' => $userId]);
            }
            $publication = Publication::query()->create([
                'id' => $id, 'client_id' => $clientId, 'artifact_id' => $artifact->id, 'work_item_id' => $workItemId, 'account_id' => $account->id,
                'platform' => $platform->value, 'format' => $format, 'caption' => $caption, 'media' => $media, 'scheduled_for' => $scheduledFor,
                'status' => $covering['policy'] === null ? 'pending_approval' : 'scheduled', 'approval_id' => $approvalId, 'policy_id' => $covering['policy']?->id,
                'idempotency_key' => $key, 'created_by' => $actor, 'run_id' => $runId, 'step_id' => $stepId,
            ]);
            $this->events->record($publication, EventType::PublishScheduled, "Publication scheduled for {$platform->label()}", [
                'status' => $publication->status, 'approval_id' => $approvalId, 'policy_id' => $covering['policy']?->id, 'scheduled_for' => $scheduledFor->toIso8601String(),
            ], $actor);

            return $publication;
        }));
    }
}
