<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Knowledge\Infrastructure\BrandKit;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Knowledge\Infrastructure\ClientFact;
use App\Modules\Knowledge\Infrastructure\EmbedClientKnowledge;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ClientMemory
{
    public const STALE_DAYS = 90;

    /**
     * Deterministic retrieval filter: approved, latest approved version of the lineage, valid_from reached; by
     * default also not expired and checked within STALE_DAYS. `$includeStale` keeps the stale ones (flagged by the caller).
     *
     * @return Builder<ClientFact>
     */
    public function currentFacts(?string $client = null, bool $includeStale = false): Builder
    {
        $now = CarbonImmutable::now();
        $query = ClientFact::query()->where('status', 'approved')
            ->where(fn (Builder $q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $now))
            ->when(! $includeStale, fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $now))
                ->where('checked_at', '>=', $now->subDays(self::STALE_DAYS)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('client_facts as newer')
                ->whereColumn('newer.client_id', 'client_facts.client_id')->whereColumn('newer.lineage_id', 'client_facts.lineage_id')
                ->whereColumn('newer.version', '>', 'client_facts.version')->where('newer.status', 'approved')
                ->where(fn ($q) => $q->whereNull('newer.valid_from')->orWhere('newer.valid_from', '<=', $now)));
        if ($client !== null) {
            $query->where('client_id', $client);
        }

        return $query;
    }

    /** @return array<string, mixed> */
    public function overview(string $client): array
    {
        $current = $this->currentFacts($client)->pluck('id')->all();
        $engine = app(KnowledgeEngine::class);
        $facts = ClientFact::query()->where('client_id', $client)->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()->map(function (ClientFact $fact) use ($current): array {
            $row = $fact->toArray();
            $row['retrievable'] = in_array($fact->getKey(), $current, true);
            $now = CarbonImmutable::now();
            $row['retrieval_status'] = $row['retrievable'] ? 'current' : match (true) {
                $fact->getAttribute('status') !== 'approved' => 'unapproved',
                $fact->getAttribute('valid_from')?->greaterThan($now) === true => 'future',
                $fact->getAttribute('valid_to')?->lessThanOrEqualTo($now) === true => 'expired',
                $fact->getAttribute('checked_at')->lessThan($now->subDays(self::STALE_DAYS)) => 'stale',
                default => 'superseded',
            };

            return $row;
        })->all();

        return ['facts' => $facts,
            'assets' => ClientAsset::query()->where('client_id', $client)->where('kind', 'image')->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()->map($this->asset(...))->all(),
            'brand_kits' => BrandKit::query()->where('client_id', $client)->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()->toArray(),
            'documents' => $engine->documents($client), 'glossary' => $engine->glossary($client), 'lessons' => $engine->lessons($client),
            'engine' => $engine->status($client), 'onboarding' => $this->onboarding($client),
            'coverage' => ['facts' => 'structured', 'semantic_search' => $engine->semanticAvailable($client) ? 'available' : 'not_available', 'archive' => 'artifacts+creative_handoffs', 'stale_after_days' => self::STALE_DAYS]];
    }

    /**
     * The client's latest onboarding run and the gates it owes, read under the caller's own scope.
     *
     * @return array{run: array<string, mixed>|null, pending_approvals: list<array{id: string, kind: string}>}
     */
    private function onboarding(string $client): array
    {
        $run = WorkflowRun::query()->where('client_id', $client)->where('definition_key', StartOnboarding::DEFINITION)->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($run === null) {
            return ['run' => null, 'pending_approvals' => []];
        }
        $pending = Approval::query()->where('run_id', $run->id)->where('status', 'pending')->orderBy('created_at')->get();

        return [
            'run' => ['id' => $run->id, 'status' => $run->status, 'outcome' => $run->outcome, 'created_at' => $run->created_at?->toIso8601String(),
                'urls' => is_array($run->trigger['urls'] ?? null) ? array_values($run->trigger['urls']) : []],
            'pending_approvals' => array_values($pending->map(fn (Approval $a): array => ['id' => $a->id, 'kind' => $a->kind])->all()),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function version(string $client, string $actor, string $kind, array $data): array
    {
        $class = $kind === 'fact' ? ClientFact::class : BrandKit::class;
        $parent = null;
        if (is_string($data['parent_id'] ?? null)) {
            $parent = $class::query()->where('client_id', $client)->findOrFail($data['parent_id']);
        }
        $lineage = $parent?->getAttribute('lineage_id') ?? (string) Str::uuid7();
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['memory-lineage:'.$lineage]);
        if ($kind === 'fact' && $parent !== null && ($parent->getAttribute('subject') !== $data['subject'] || $parent->getAttribute('attribute') !== $data['attribute'])) {
            throw ValidationException::withMessages(['parent_id' => 'A revision must keep subject and attribute.']);
        }
        if ($kind === 'brand_kit') {
            $this->logos($client, $data['logo_asset_ids']);
        }
        $row = $class::query()->create($data + ['client_id' => $client, 'created_by' => $actor, 'created_at' => CarbonImmutable::now(),
            'lineage_id' => $lineage, 'version' => ((int) $class::query()->where('lineage_id', $lineage)->max('version')) + 1]);

        return $row->refresh()->toArray();
    }

    /** @return array<string, mixed> */
    public function approve(string $client, string $id, string $actor, string $kind, ?int $expected): array
    {
        $class = match ($kind) {
            'fact' => ClientFact::class, 'asset' => ClientAsset::class, default => BrandKit::class
        };
        $row = $class::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id);
        if ($expected !== null && (int) $row->getAttribute('version') !== $expected) {
            throw new ConflictHttpException('Version does not match the version being approved.');
        }
        if ($row->getAttribute('status') === 'approved') {
            return $kind === 'asset' ? $this->asset($row) : $row->toArray();
        }
        if ($row->getAttribute('status') === 'rejected') {
            throw new ConflictHttpException('This version was rejected; propose a new version instead.');
        }
        if ($kind !== 'asset') {
            $lineage = (string) $row->getAttribute('lineage_id');
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['memory-lineage:'.$lineage]);
            if ($class::query()->where('client_id', $client)->where('lineage_id', $lineage)->where('status', 'approved')->where('version', '>', $row->getAttribute('version'))->exists()) {
                throw new ConflictHttpException('A newer version is already approved.');
            }
        }
        if ($kind === 'brand_kit') {
            $this->logos($client, $row->getAttribute('logo_asset_ids'));
        }
        $row->forceFill(['status' => 'approved', 'approved_by' => $actor, 'approved_at' => CarbonImmutable::now()])->save();
        if ($kind === 'fact') {
            EmbedClientKnowledge::dispatch($client)->afterCommit();
        }

        return $kind === 'asset' ? $this->asset($row->refresh()) : $row->refresh()->toArray();
    }

    /**
     * Rejects a proposed fact or brand kit version with a reason (p2.onboarding). Idempotent: a
     * version already rejected is returned unchanged; an approved one cannot be rejected (a newer
     * version replaces it). The row stays, so the decision and its reason remain on record.
     *
     * @return array<string, mixed>
     */
    public function reject(string $client, string $id, string $actor, string $kind, string $reason, ?int $expected): array
    {
        $class = $kind === 'fact' ? ClientFact::class : BrandKit::class;
        $row = $class::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id);
        if ($expected !== null && (int) $row->getAttribute('version') !== $expected) {
            throw new ConflictHttpException('Version does not match the version being rejected.');
        }
        if ($row->getAttribute('status') === 'rejected') {
            return $row->toArray();
        }
        if ($row->getAttribute('status') === 'approved') {
            throw new ConflictHttpException('An approved version cannot be rejected; propose a new version instead.');
        }
        $row->forceFill(['status' => 'rejected', 'rejected_by' => $actor, 'rejected_at' => CarbonImmutable::now(), 'rejection_reason' => $reason])->save();

        return $row->refresh()->toArray();
    }

    /** @return array<string, mixed> */
    public function asset(Model $asset): array
    {
        $row = $asset->toArray();
        unset($row['storage_key']);

        return $row;
    }

    /** @param list<string> $ids */
    private function logos(string $client, array $ids): void
    {
        if (ClientAsset::query()->where('client_id', $client)->where('kind', 'image')->where('status', 'approved')->whereIn('id', $ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['logo_asset_ids' => 'Every logo must be an approved asset of this client.']);
        }
    }
}
