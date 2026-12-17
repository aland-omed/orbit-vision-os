<?php

declare(strict_types=1);

namespace App\Modules\Costs\Application;

use App\Modules\Costs\Domain\Usd;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read models of p7.cost_opt over the cost ledger. Every amount is an estimate until reconciled. */
final class CostReports
{
    /**
     * Spend per role and model. Ledger rows without a step (Director turns, agency work) are grouped as `(no step)`.
     * The cache hit ratio is cache reads over all input-side tokens (input + cache read + cache write).
     *
     * @return list<array<string, mixed>>
     */
    public function byRole(?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $q = DB::table('cost_ledger as cl')->leftJoin('run_steps as rs', 'rs.id', '=', 'cl.step_id')
            ->selectRaw("coalesce(rs.role_key, '(no step)') as role_key, coalesce(cl.model, cl.operation) as model, count(distinct cl.step_id)::int as steps, coalesce(sum(cl.usd_estimate), 0)::text as usd,
                coalesce(sum(cl.input_tokens), 0)::bigint as input_tokens, coalesce(sum(cl.output_tokens), 0)::bigint as output_tokens,
                coalesce(sum(cl.cache_read_tokens), 0)::bigint as cache_read_tokens, coalesce(sum(cl.cache_write_tokens), 0)::bigint as cache_write_tokens")
            ->groupByRaw("coalesce(rs.role_key, '(no step)'), coalesce(cl.model, cl.operation)")->orderByRaw('sum(cl.usd_estimate) desc')->orderByRaw("coalesce(rs.role_key, '(no step)')")->orderByRaw('coalesce(cl.model, cl.operation)');
        if ($from !== null) {
            $q->where('cl.occurred_at', '>=', $from->utc()->format('Y-m-d H:i:s.u\Z'));
        }
        if ($to !== null) {
            $q->where('cl.occurred_at', '<', $to->utc()->format('Y-m-d H:i:s.u\Z'));
        }

        return array_values($q->get()->map(function (object $r): array {
            $inputSide = (int) $r->input_tokens + (int) $r->cache_read_tokens + (int) $r->cache_write_tokens;

            return ['role_key' => $r->role_key, 'model' => $r->model, 'steps' => (int) $r->steps, 'usd_estimate' => Usd::of((string) $r->usd)->amount, 'input_tokens' => (int) $r->input_tokens,
                'output_tokens' => (int) $r->output_tokens, 'cache_read_tokens' => (int) $r->cache_read_tokens, 'cache_write_tokens' => (int) $r->cache_write_tokens,
                'cache_hit_ratio' => $inputSide === 0 ? null : round((int) $r->cache_read_tokens / $inputSide, 4), 'estimate' => true];
        })->all());
    }

    /**
     * Mean measured cost of finished runs of a definition (the before and after numbers of a change).
     *
     * @return array{definition: string, runs: int, mean_usd: string|null, min_usd: string|null, max_usd: string|null, since: string|null, estimate: bool}
     */
    public function runCost(string $definition, ?CarbonImmutable $since): array
    {
        $q = DB::table('workflow_runs')->where('definition_key', $definition)->where('status', 'completed');
        if ($since !== null) {
            $q->where('created_at', '>=', $since->utc()->format('Y-m-d H:i:s.u\Z'));
        }
        $r = $q->selectRaw('count(*)::int as runs, coalesce(avg(cost_usd), 0)::text as mean, coalesce(min(cost_usd), 0)::text as min, coalesce(max(cost_usd), 0)::text as max')->first();
        $runs = $r === null ? 0 : (int) $r->runs;

        return ['definition' => $definition, 'runs' => $runs, 'mean_usd' => $r !== null && $runs > 0 ? Usd::of((string) $r->mean)->amount : null,
            'min_usd' => $r !== null && $runs > 0 ? Usd::of((string) $r->min)->amount : null, 'max_usd' => $r !== null && $runs > 0 ? Usd::of((string) $r->max)->amount : null,
            'since' => $since?->utc()->toIso8601ZuluString(), 'estimate' => true];
    }
}
