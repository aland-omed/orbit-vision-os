<?php

declare(strict_types=1);

namespace App\Modules\Events\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Policy\Infrastructure\SystemFlag;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Top-bar counters (docs/UI-UX.md Command Center). Every value comes from a real query; a counter
 * whose data does not exist yet says so and names the step that delivers it, instead of a number.
 */
final class GetDashboardCounters
{
    /** @return array<string, mixed> */
    public function handle(?CarbonImmutable $now = null): array
    {
        $local = ($now ?? CarbonImmutable::now())->setTimezone((string) config('orbit.agency_timezone'));
        $dayFrom = $local->startOfDay()->utc()->format('Y-m-d H:i:s.u\Z');
        $dayTo = $local->startOfDay()->addDay()->utc()->format('Y-m-d H:i:s.u\Z');
        $monthFrom = $local->startOfMonth()->utc()->format('Y-m-d H:i:s.u\Z');
        $monthTo = $local->startOfMonth()->addMonth()->utc()->format('Y-m-d H:i:s.u\Z');

        $spend = DB::selectOne(
            'select coalesce(sum(usd_estimate) filter (where occurred_at >= ? and occurred_at < ?), 0)::text as today,
                    coalesce(sum(usd_estimate), 0)::text as month
             from cost_ledger where occurred_at >= ? and occurred_at < ?',
            [$dayFrom, $dayTo, $monthFrom, $monthTo],
        );
        try {
            $budget = Usd::zero();
            foreach (Client::query()->where('status', 'active')->get(['monthly_ai_budget_usd']) as $client) {
                $budget = $budget->plus(Usd::of((string) ($client->monthly_ai_budget_usd ?? config('orbit.budgets.client_monthly_usd'))));
            }
        } catch (InvalidArgumentException) {
            $budget = null; // a malformed configured budget: say so instead of failing the whole top bar
        }

        return [
            'ai_paused' => self::aiPaused(),
            // Pending approvals the caller can see (RLS), p1.approval.
            'approvals_waiting' => ['available' => true, 'value' => DB::table('approvals')->where('status', 'pending')->count()],
            'runs_active' => ['available' => true, 'value' => DB::table('workflow_runs')->whereIn('status', ['queued', 'running', 'blocked', 'awaiting_approval'])->count()],
            'ai_spend' => $budget === null ? ['available' => false, 'reason' => 'The configured monthly budget is not a valid amount.', 'delivered_by' => null] : [
                'available' => true,
                'today_usd' => (string) Usd::of((string) $spend->today),
                'month_usd' => (string) Usd::of((string) $spend->month),
                'month_budget_usd' => (string) $budget,
                'estimate' => true,
            ],
            'production_load' => ['available' => false, 'reason' => 'Production planning arrives with the producer step.', 'delivered_by' => 'p4.producer'],
        ];
    }

    public static function aiPaused(): bool
    {
        return (bool) (SystemFlag::query()->find('ai_paused')?->value['paused'] ?? false);
    }
}
