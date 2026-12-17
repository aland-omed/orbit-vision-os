<?php

declare(strict_types=1);

namespace App\Modules\Creative\Http;

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Creative\Application\Qa\CheckResult;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\QaCheck;
use App\Modules\Creative\Infrastructure\QaReview;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * `GET /api/v1/studio/qa` (docs/API-CONTRACTS.md "Phase 3 QA"): per run, the deterministic check results of each design
 * spec, the Reviewer's stored findings and the revision history of the graphic's approval, including revisions the
 * platform asked for itself when a check failed. Persisted rows only, through the caller's database scope.
 */
final class QaStudioController
{
    public const RUNS = 20;

    public function index(): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $runIds = DesignSpec::query()->orderByDesc('created_at')->limit(400)->pluck('run_id')->unique()->take(self::RUNS)->values()->all();
        $thresholds = ['color_delta_e' => config('orbit.qa.color_delta_e'), 'logo_min_correlation' => config('orbit.qa.logo_min_correlation'), 'logo_max_mad' => config('orbit.qa.logo_max_mad'), 'safe_zones' => config('orbit.qa.safe_zones')];
        if ($runIds === []) {
            return ApiResponse::ok(['runs' => [], 'thresholds' => $thresholds, 'check_keys' => CheckResult::KEYS]);
        }
        $runs = WorkflowRun::query()->whereIn('id', $runIds)->get()->keyBy('id');
        $names = Client::query()->whereIn('id', $runs->pluck('client_id')->filter()->all())->pluck('name', 'id');
        $specs = DesignSpec::query()->whereIn('run_id', $runIds)->orderBy('created_at')->get();
        $artifacts = Artifact::query()->whereIn('run_id', $runIds)->whereIn('kind', ['design_spec', 'graphic', 'carousel'])->orderBy('created_at')->get();
        $checks = QaCheck::query()->whereIn('run_id', $runIds)->orderBy('created_at')->get()->groupBy('artifact_version_id');
        $reviews = QaReview::query()->whereIn('run_id', $runIds)->orderBy('created_at')->get()->groupBy('artifact_version_id');
        $approvals = Approval::query()->whereIn('run_id', $runIds)->where('kind', 'graphic')->orderBy('created_at')->get()->groupBy('run_id');

        $out = [];
        foreach ($runIds as $runId) {
            $run = $runs->get($runId);
            if (! $run instanceof WorkflowRun) {
                continue;
            }
            $byId = $artifacts->where('run_id', $runId)->keyBy('id');
            $latest = [];
            foreach ($specs->where('run_id', $runId) as $s) {
                $a = $byId->get($s->artifact_id);
                if ($a instanceof Artifact) {
                    $latest[$a->lineage_id] = [$s, $a];
                }
            }
            $graphic = $artifacts->where('run_id', $runId)->whereIn('kind', ['graphic', 'carousel'])->last();
            $out[] = [
                'run_id' => $runId, 'client_id' => $run->client_id, 'client_name' => $run->client_id === null ? null : ($names[$run->client_id] ?? null),
                'definition_key' => $run->definition_key, 'run_status' => $run->status,
                'specs' => array_values(array_map(fn (array $pair): array => $this->spec($pair[0], $pair[1], $checks->get($pair[1]->id) ?? collect(), $reviews->get($pair[1]->id) ?? collect()), $latest)),
                'graphic' => $graphic instanceof Artifact ? ['artifact_id' => $graphic->id, 'kind' => $graphic->kind, 'status' => $graphic->status, 'version' => $graphic->version, 'reviews' => ($reviews->get($graphic->id) ?? collect())->map($this->review(...))->values()->all()] : null,
                'revisions' => ($approvals->get($runId) ?? collect())->map(fn (Approval $ap): array => [
                    'approval_id' => $ap->id, 'round' => $ap->round, 'status' => $ap->status, 'reason_code' => $ap->reason_code, 'note' => $ap->decision_note,
                    'source' => ($ap->decision_result['source'] ?? null) === 'qa' ? 'qa' : ($ap->status === 'pending' ? 'pending' : 'owner'),
                    'created_at' => self::iso($ap->created_at), 'decided_at' => self::iso($ap->decided_at),
                ])->values()->all(),
            ];
        }

        return ApiResponse::ok(['runs' => $out, 'thresholds' => $thresholds, 'check_keys' => CheckResult::KEYS]);
    }

    /**
     * @param  Collection<int, QaCheck>  $checks
     * @param  Collection<int, QaReview>  $reviews
     * @return array<string, mixed>
     */
    private function spec(DesignSpec $spec, Artifact $artifact, $checks, $reviews): array
    {
        // Check history: one entry per run of the checks (a basis), newest last; the table shows the newest.
        $history = [];
        foreach ($checks->groupBy('basis_hash') as $rows) {
            $first = $rows->first();
            $history[] = ['created_at' => self::iso($first instanceof QaCheck ? $first->created_at : null), 'passed' => $rows->every(fn (QaCheck $c): bool => $c->passed), 'failed' => $rows->filter(fn (QaCheck $c): bool => ! $c->passed)->pluck('check_key')->values()->all()];
        }
        $last = $checks->last();
        $newest = $last instanceof QaCheck ? $last->basis_hash : null;
        $current = $checks->where('basis_hash', $newest)->keyBy('check_key');

        return [
            'artifact_id' => $artifact->id, 'title' => $artifact->title, 'version' => $artifact->version, 'template_key' => $spec->template_key, 'locales' => $spec->locales,
            'checks' => array_map(function (string $key) use ($current): array {
                $c = $current->get($key);

                return $c === null ? ['check_key' => $key, 'status' => 'not_run', 'passed' => null, 'summary' => null, 'items' => [], 'created_at' => null]
                    : ['check_key' => $key, 'status' => $c->passed ? 'pass' : 'fail', 'passed' => $c->passed, 'summary' => $c->summary, 'items' => $this->items($c), 'created_at' => self::iso($c->created_at)];
            }, CheckResult::KEYS),
            'check_runs' => $history,
            'reviews' => $reviews->map($this->review(...))->values()->all(),
        ];
    }

    /**
     * Items as stored; the region crops only on failing items, so the page does not carry them for passes.
     *
     * @return list<array<string, mixed>>
     */
    private function items(QaCheck $c): array
    {
        return array_values(array_map(function (array $i): array {
            if (($i['passed'] ?? false) === true) {
                unset($i['evidence']);
            }

            return $i;
        }, (array) ($c->detail['items'] ?? [])));
    }

    /** @return array<string, mixed> */
    private function review(QaReview $r): array
    {
        return ['id' => $r->id, 'artifact_id' => $r->artifact_version_id, 'verdict' => $r->verdict, 'findings' => $r->findings, 'checks_run' => $r->checks_run, 'needs_native_review' => $r->needs_native_review, 'pixels_seen' => $r->pixels_seen, 'created_at' => self::iso($r->created_at)];
    }

    private static function iso(?CarbonInterface $at): ?string
    {
        return $at?->toIso8601String();
    }
}
