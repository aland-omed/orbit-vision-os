<?php

declare(strict_types=1);

namespace App\Modules\Evals\Application;

use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read models of p7.evals: runs, prompt version comparison and agent reliability from persisted rows. */
final readonly class EvalReports
{
    public function __construct(private DatabaseScope $scope) {}

    /** @return list<array<string, mixed>> */
    public function runs(?string $role): array
    {
        return $this->scope->runAsOwner(function () use ($role): array {
            $q = DB::table('eval_runs')->orderByDesc('started_at')->orderByDesc('id')->limit(100);
            if ($role !== null) {
                $q->where('role_key', $role);
            }

            return array_values($q->get()->map(fn (object $r): array => RunEval::present($r))->all());
        });
    }

    /**
     * Per prompt version of a role: runs, mean total score and schema failure rate. Only real
     * executors are comparable; fake replays are listed apart so they never look like a prompt result.
     *
     * @return array{role_key: string, versions: list<array<string, mixed>>}
     */
    public function compare(string $role): array
    {
        return $this->scope->runAsOwner(function () use ($role): array {
            $rows = DB::table('eval_runs')->where('role_key', $role)->selectRaw(
                'prompt_version, executor, count(*)::int as runs, sum(cases_total)::int as cases, sum(schema_failures)::int as schema_failures, round(avg(mean_total), 2)::float as mean_total, round(avg(mean_deterministic), 2)::float as mean_deterministic',
            )->groupBy('prompt_version', 'executor')->orderBy('prompt_version')->orderBy('executor')->get();

            return ['role_key' => $role, 'versions' => array_values($rows->map(fn (object $r): array => [
                'prompt_version' => (int) $r->prompt_version, 'executor' => $r->executor, 'comparable' => $r->executor !== 'fake', 'runs' => (int) $r->runs, 'cases' => (int) $r->cases,
                'mean_total' => $r->mean_total, 'mean_deterministic' => $r->mean_deterministic,
                'schema_failure_rate' => (int) $r->cases === 0 ? 0.0 : round((int) $r->schema_failures / (int) $r->cases, 4),
            ])->all())];
        });
    }

    /**
     * Agent reliability per role over a window, from persisted rows only: step count, steps that ended
     * with an invalid-output error, steps whose spend passed their reserved ceiling, budget blockers,
     * and `tool.denied` events.
     *
     * @return list<array{role_key: string, steps: int, schema_failures: int, budget_overruns: int, budget_blocks: int, denials: int}>
     */
    public function reliability(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->scope->runAsOwner(function () use ($from, $to): array {
            $f = $from->utc()->format('Y-m-d H:i:s.u\Z');
            $t = $to->utc()->format('Y-m-d H:i:s.u\Z');
            $steps = DB::table('run_steps')->where('created_at', '>=', $f)->where('created_at', '<', $t)->selectRaw(
                "role_key, count(*)::int as steps, count(*) filter (where error->>'class' = 'invalid_output')::int as schema_failures, count(*) filter (where max_budget_usd is not null and cost_usd > max_budget_usd + image_budget_usd)::int as budget_overruns",
            )->groupBy('role_key')->get()->keyBy('role_key');
            $blocks = DB::table('blockers')->join('run_steps', 'run_steps.id', '=', 'blockers.step_id')->where('blockers.reason_code', 'budget')
                ->where('blockers.created_at', '>=', $f)->where('blockers.created_at', '<', $t)->selectRaw('run_steps.role_key, count(*)::int as n')->groupBy('run_steps.role_key')->pluck('n', 'role_key');
            $denials = DB::table('events')->where('type', 'tool.denied')->where('occurred_at', '>=', $f)->where('occurred_at', '<', $t)->whereNotNull('role_key')
                ->selectRaw('role_key, count(*)::int as n')->groupBy('role_key')->pluck('n', 'role_key');

            $roles = array_values(array_unique([...$steps->keys()->all(), ...$blocks->keys()->all(), ...$denials->keys()->all()]));
            sort($roles);

            return array_map(fn (string $role): array => [
                'role_key' => $role, 'steps' => (int) ($steps[$role]->steps ?? 0), 'schema_failures' => (int) ($steps[$role]->schema_failures ?? 0),
                'budget_overruns' => (int) ($steps[$role]->budget_overruns ?? 0), 'budget_blocks' => (int) ($blocks[$role] ?? 0), 'denials' => (int) ($denials[$role] ?? 0),
            ], $roles);
        });
    }
}
