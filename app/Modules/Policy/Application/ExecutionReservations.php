<?php

declare(strict_types=1);

namespace App\Modules\Policy\Application;

use App\Modules\Costs\Domain\Usd;
use App\Modules\Policy\Infrastructure\ExecutionReservation;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\StepSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Per-execution liabilities; callers hold their step/turn lock and admission budget locks. */
final readonly class ExecutionReservations
{
    public function __construct(private DatabaseScope $scope) {}

    public static function lockAgency(): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['budget:agency']);
    }

    public function reserveStep(RunStep $step, Usd $ceiling, ?int $startCount = null): void
    {
        $startCount ??= $step->start_count;
        $this->scope->runAsOwner(fn () => ExecutionReservation::query()->firstOrCreate(
            ['execution_key' => "step:{$step->id}:start:{$startCount}"],
            ['step_id' => $step->id, 'run_id' => $step->run_id, 'client_id' => $step->client_id,
                'start_count' => $startCount, 'ceiling_usd' => (string) $ceiling,
                'reserved_at' => CarbonImmutable::now()],
        ));
    }

    public function reserveDirector(string $turnId, Usd $ceiling): void
    {
        $this->scope->runAsOwner(fn () => ExecutionReservation::query()->firstOrCreate(
            ['execution_key' => "director:{$turnId}"],
            ['director_turn_id' => $turnId, 'ceiling_usd' => (string) $ceiling, 'reserved_at' => CarbonImmutable::now()],
        ));
    }

    public function settleStep(RunStep $step, string $sessionId, string $accountingStatus): void
    {
        $start = StepSession::startOf($step, $sessionId);
        if ($start === null) {
            return;
        }
        $this->settle("step:{$step->id}:start:{$start}", $accountingStatus);
        if ($start === $step->start_count) {
            $step->update(['accounting_status' => $accountingStatus]);
        }
    }

    public function settleDirector(string $turnId, string $accountingStatus): void
    {
        $this->settle("director:{$turnId}", $accountingStatus);
    }

    public function releaseTombstoned(string $stepId, int $startCount): void
    {
        $this->settle("step:{$stepId}:start:{$startCount}", 'not_incurred');
    }

    public function releaseUnstarted(RunStep $step): void
    {
        $this->settle($step->startKey(), 'not_incurred');
        $step->update(['accounting_status' => 'not_incurred']);
    }

    private function settle(string $key, string $status): void
    {
        if (! in_array($status, ['unknown', 'estimated', 'confirmed', 'not_incurred', 'not_billable'], true)) {
            throw new InvalidArgumentException('Invalid accounting status.');
        }
        $this->scope->runAsOwner(function () use ($key, $status): void {
            // Unknown reports never reopen an already settled execution.
            $query = ExecutionReservation::query()->where('execution_key', $key)->whereNull('released_at');
            $query->update(['accounting_status' => $status] + ($status === 'unknown' ? [] : ['released_at' => CarbonImmutable::now()]));
        });
    }

    /**
     * Ledger plus outstanding liabilities, in one statement/snapshot. Old manual fixture rows
     * without a reservation remain counted during the migration transition. Unknown liabilities
     * carry across month boundaries; only known ledger spend uses the requested calendar month.
     *
     * @param  list<mixed>  $ledgerBindings
     * @param  list<mixed>  $reservationBindings
     * @param  list<mixed>  $legacyBindings
     */
    public function committed(string $ledgerWhere, array $ledgerBindings, string $reservationWhere, array $reservationBindings, string $legacyWhere = 'false', array $legacyBindings = []): Usd
    {
        $row = DB::selectOne("select (
            (select coalesce(sum(l.usd_estimate), 0) from cost_ledger l where {$ledgerWhere})
            + (select coalesce(sum(greatest(r.ceiling_usd - coalesce((
                select sum(x.usd_estimate) from cost_ledger x where
                (r.director_turn_id is not null and x.idempotency_key = r.execution_key)
                or (r.step_id is not null and x.step_id = r.step_id and exists (
                    select 1 from step_sessions ss where ss.step_id = r.step_id and ss.start_count = r.start_count
                    and left(x.idempotency_key, length('step:' || r.step_id || ':session:' || ss.session_id || ':')) = 'step:' || r.step_id || ':session:' || ss.session_id || ':'
                ))
            ), 0), 0)), 0) from execution_reservations r where r.released_at is null and {$reservationWhere})
            + (select coalesce(sum(greatest(s.max_budget_usd + s.image_budget_usd - coalesce((select sum(x.usd_estimate) from cost_ledger x where x.step_id = s.id), 0), 0)), 0)
                from run_steps s where s.max_budget_usd is not null and s.reservation_released_at is null
                and not exists (select 1 from execution_reservations r where r.step_id = s.id and r.start_count = s.start_count)
                and {$legacyWhere})
            )::text as v", [...$ledgerBindings, ...$reservationBindings, ...$legacyBindings]);

        return Usd::of((string) $row->v);
    }
}
