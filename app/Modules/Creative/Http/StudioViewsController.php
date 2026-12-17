<?php

declare(strict_types=1);

namespace App\Modules\Creative\Http;

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Creative\Application\ConceptViews;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Reads for the Strategy, Concepts review and Script packages pages (p2.creative_roles,
 * docs/API-CONTRACTS.md "Phase 2 creative roles"). `view-office`; rows come through the caller's
 * database scope, so row-level security decides what is visible. Persisted rows only; nothing here
 * writes. Decisions go through the existing `POST /approvals`.
 */
final class StudioViewsController
{
    public const LIMIT = 50;

    /** Approved strategy artifacts (the newest approved version of each lineage), newest first. */
    public function strategies(): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $rows = Artifact::query()->where('kind', 'strategy')->where('status', 'approved')->orderByDesc('decided_at')->orderByDesc('id')->limit(self::LIMIT * 4)->get();
        $seen = [];
        $latest = [];
        foreach ($rows as $a) {
            if (isset($seen[$a->lineage_id])) {
                continue;
            }
            $seen[$a->lineage_id] = true;
            $latest[] = $a;
            if (count($latest) >= self::LIMIT) {
                break;
            }
        }
        $names = $this->clientNames($latest);

        return ApiResponse::ok(['strategies' => array_map(fn (Artifact $a): array => $this->artifact($a, $names) + ['content' => $a->content], $latest)]);
    }

    public function concepts(): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $rows = $this->gated('concept');
        $names = $this->clientNames($rows);
        $approvals = $this->approvals($rows);

        return ApiResponse::ok(['reviews' => array_map(fn (Artifact $a): array => $this->artifact($a, $names) + [
            'approval' => $approvals[$a->approval_id ?? ''] ?? null,
        ] + ConceptViews::forArtifact($a), $rows)]);
    }

    public function scriptPackages(): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $rows = $this->gated('script_package');
        $names = $this->clientNames($rows);
        $approvals = $this->approvals($rows);

        return ApiResponse::ok(['packages' => array_map(fn (Artifact $a): array => $this->artifact($a, $names) + [
            'approval' => $approvals[$a->approval_id ?? ''] ?? null,
            'content' => $a->content,
        ], $rows)]);
    }

    /** @return list<Artifact> artifacts of the kind that reached an approval gate, newest first */
    private function gated(string $kind): array
    {
        return array_values(Artifact::query()->where('kind', $kind)->whereNotNull('approval_id')->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT)->get()->all());
    }

    /**
     * @param  list<Artifact>  $rows
     * @return array<string, string>
     */
    private function clientNames(array $rows): array
    {
        $ids = array_values(array_unique(array_map(fn (Artifact $a): string => $a->client_id, $rows)));

        return $ids === [] ? [] : Client::query()->whereIn('id', $ids)->pluck('name', 'id')->map(fn (mixed $n): string => (string) $n)->all();
    }

    /**
     * @param  list<Artifact>  $rows
     * @return array<string, array<string, mixed>> approval id => the card subject the approval UI reads
     */
    private function approvals(array $rows): array
    {
        $ids = array_values(array_filter(array_unique(array_map(fn (Artifact $a): ?string => $a->approval_id, $rows))));
        if ($ids === []) {
            return [];
        }
        $out = [];
        $approvals = Approval::query()->whereIn('id', $ids)->get();
        $steps = RunStep::query()->whereIn('id', $approvals->pluck('step_id')->all())->get()->keyBy('id');
        $runs = WorkflowRun::query()->whereIn('id', $approvals->pluck('run_id')->all())->get()->keyBy('id');
        $names = Client::query()->whereIn('id', $approvals->pluck('client_id')->filter()->all())->pluck('name', 'id');
        foreach ($approvals as $a) {
            $step = $steps[$a->step_id] ?? null;
            $summary = $step instanceof RunStep ? ($step->output['summary_for_next_role'] ?? null) : null;
            $out[$a->id] = [
                'id' => $a->id,
                'kind' => $a->kind,
                'status' => $a->status,
                'run_id' => $a->run_id,
                'step_id' => $a->step_id,
                'step_key' => $a->step_key,
                'role_key' => $step instanceof RunStep ? $step->role_key : null,
                'definition_key' => ($runs[$a->run_id] ?? null)?->definition_key,
                'client_name' => $a->client_id === null ? null : ($names[$a->client_id] ?? null),
                'round' => $a->round,
                'summary' => is_string($summary) && $summary !== '' ? mb_substr($summary, 0, 500) : null,
                'created_at' => self::iso($a->created_at),
                'decision_note' => $a->decision_note,
                'reason_code' => $a->reason_code,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function artifact(Artifact $a, array $names): array
    {
        return [
            'artifact_id' => $a->id,
            'client_id' => $a->client_id,
            'client_name' => $names[$a->client_id] ?? null,
            'run_id' => $a->run_id,
            'kind' => $a->kind,
            'title' => $a->title,
            'status' => $a->status,
            'version' => $a->version,
            'lineage_id' => $a->lineage_id,
            'decided_at' => self::iso($a->decided_at),
            'created_at' => self::iso($a->created_at),
        ];
    }

    private static function iso(?CarbonInterface $at): ?string
    {
        return $at?->toImmutable()->utc()->toIso8601ZuluString('microsecond');
    }
}
