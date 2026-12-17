<?php

declare(strict_types=1);

namespace App\Modules\Policy\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Policy\Domain\BudgetExceeded;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The budget arithmetic for starting a step (docs/WORKFLOWS.md "budget check before every step").
 *
 * Committed spend = ledger rows + the unspent part of every open reservation: a started step
 * reserves its ceiling (agent budget + image budget) minus what its current start has spent (rows
 * keyed by an earlier start's session, `step_sessions`, belong to that start), until the reservation
 * is released (completion handler or owner decision). Recovery does not release it, because an
 * interrupted attempt's spend is unknown. A new
 * step fits when committed spend + its own ceiling stays within the run budget and the client's
 * monthly budget (equality allowed). Callers must hold the run and client budget locks
 * (EnforceStepBudget) so two checks cannot both pass on the same headroom.
 */
final readonly class CheckBudget
{
    public function __construct(private DatabaseScope $scope, private ExecutionReservations $reservations) {}

    /**
     * @throws BudgetExceeded when the step does not fit
     * @throws InvalidArgumentException when a stored or configured limit is not a valid amount
     */
    public function assertStepFits(RunStep $step, Usd $stepCeiling, ?CarbonImmutable $now = null): void
    {
        $this->scope->runAsOwner(fn () => $this->check($step, $stepCeiling, $now));
    }

    private function check(RunStep $step, Usd $stepCeiling, ?CarbonImmutable $now): void
    {
        $run = WorkflowRun::query()->findOrFail($step->run_id);

        // Every previous execution counts, including earlier starts of this same row.
        $runCommitted = $this->reservations->committed('l.run_id = ?', [$run->id], 'r.run_id = ?', [$run->id], 's.run_id = ?', [$run->id]);
        $runLimit = Usd::of((string) $run->budget_usd);
        if ($runCommitted->plus($stepCeiling)->greaterThan($runLimit)) {
            throw new BudgetExceeded('run', $runLimit, $runCommitted, $stepCeiling);
        }

        $this->assertAgencyFits($stepCeiling, $now);

        if ($run->client_id === null) {
            return;
        }
        $client = Client::query()->findOrFail($run->client_id);
        // The month is the client's calendar month in the client's timezone, compared in UTC.
        $local = ($now ?? CarbonImmutable::now())->setTimezone($client->timezone);
        $from = $local->startOfMonth()->utc()->toIso8601ZuluString();
        $to = $local->startOfMonth()->addMonth()->utc()->toIso8601ZuluString();
        $monthCommitted = $this->reservations->committed(
            'l.client_id = ? and l.occurred_at >= ? and l.occurred_at < ?',
            [$client->id, $from, $to], 'r.client_id = ?', [$client->id], 's.client_id = ?', [$client->id],
        );
        $monthLimit = Usd::of((string) ($client->monthly_ai_budget_usd ?? config('orbit.budgets.client_monthly_usd')));
        if ($monthCommitted->plus($stepCeiling)->greaterThan($monthLimit)) {
            throw new BudgetExceeded('client_month', $monthLimit, $monthCommitted, $stepCeiling);
        }
    }

    public function assertAgencyFits(Usd $ceiling, ?CarbonImmutable $now = null): void
    {
        $this->scope->runAsOwner(function () use ($ceiling, $now): void {
            $local = ($now ?? CarbonImmutable::now())->setTimezone((string) config('orbit.agency_timezone'));
            $from = $local->startOfMonth()->utc()->toIso8601ZuluString();
            $to = $local->startOfMonth()->addMonth()->utc()->toIso8601ZuluString();
            $committed = $this->reservations->committed('l.occurred_at >= ? and l.occurred_at < ?', [$from, $to], 'true', [], 'true');
            $limit = Usd::of((string) config('orbit.budgets.agency_monthly_usd'));
            if ($committed->plus($ceiling)->greaterThan($limit)) {
                throw new BudgetExceeded('agency_month', $limit, $committed, $ceiling);
            }
        });
    }
}
