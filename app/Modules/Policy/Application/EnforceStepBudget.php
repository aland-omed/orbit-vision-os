<?php

declare(strict_types=1);

namespace App\Modules\Policy\Application;

use App\Modules\Costs\Domain\Usd;
use App\Modules\Policy\Domain\BudgetExceeded;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\BlockStep;
use App\Modules\Workflows\Domain\IllegalTransition;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The dispatcher's gate and the only way a step starts: under the run's and the client's budget
 * locks, the budget check and the transition queued → running (with the step's reservation) happen
 * in one transaction, so two steps can never both claim the same headroom. When the step does not
 * fit, it is blocked with reason `budget`; when the budget itself cannot be evaluated (for example
 * a malformed configured limit), it is blocked with reason `policy`. Never silently continues.
 */
final readonly class EnforceStepBudget
{
    public function __construct(private CheckBudget $check, private BlockStep $block, private DatabaseScope $scope, private ExecutionReservations $reservations, private BillableExecutionPolicy $billing, private OptionalImagery $optionalImages) {}

    /** @return bool true when the step was started, false when it was blocked */
    public function startIfWithinBudget(RunStep $step, Usd $maxBudgetUsd, ?Usd $imageBudgetUsd = null): bool
    {
        $imageBudgetUsd ??= Usd::zero();

        return DB::transaction(fn (): bool => $this->scope->runAsOwner(function () use ($step, $maxBudgetUsd, $imageBudgetUsd): bool {
            $locked = RunStep::query()->lockForUpdate()->findOrFail($step->id);
            // Safe to run twice: a step already started with this reservation is a no-op success.
            if ($locked->status === 'running' && $locked->max_budget_usd === (string) $maxBudgetUsd && ($locked->image_budget_usd === (string) $imageBudgetUsd || (Usd::of($locked->image_budget_usd)->isZero() && $this->optionalImages->mayOmit($locked)))) {
                return true;
            }
            if ($locked->status !== 'queued') {
                throw IllegalTransition::step($locked->status, 'running');
            }
            ExecutionReservations::lockAgency();
            // Budget locks in a fixed order (run, then client) so concurrent starts serialize.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ["budget:run:{$locked->run_id}"]);
            if ($locked->client_id !== null) {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ["budget:client:{$locked->client_id}"]);
            }

            // Blocking happens in this same transaction (the step lock is held), so no other
            // dispatcher can start the step between the failed check and the block.
            try {
                $this->billing->assertEnabled('anthropic');
                if (! $imageBudgetUsd->isZero()) {
                    try {
                        $this->billing->assertEnabled('openai');
                    } catch (InvalidArgumentException $e) {
                        if (! $this->optionalImages->mayOmit($locked)) {
                            throw $e;
                        }
                        $imageBudgetUsd = Usd::zero();
                    }
                }
                $ceiling = $maxBudgetUsd->plus($imageBudgetUsd);
                $this->check->assertStepFits($locked, $ceiling);
            } catch (BudgetExceeded $e) {
                $this->block->handle($locked, 'budget', ($e->scope === 'run' ? 'Run budget' : ($e->scope === 'agency_month' ? 'Agency monthly budget' : 'Monthly client budget')).' would be exceeded; step blocked for owner decision', $e->detail());

                return false;
            } catch (InvalidArgumentException $e) {
                $this->block->handle($locked, 'policy', 'Budget could not be evaluated; step blocked', ['error' => $e->getMessage()]);

                return false;
            }

            // Install the new liability before observers can cancel or settle this start.
            // Both writes are in this transaction and roll back together.
            $this->reservations->reserveStep($locked, $ceiling, $locked->start_count + 1);
            $locked->update([
                'status' => 'running',
                'max_budget_usd' => (string) $maxBudgetUsd,
                'image_budget_usd' => (string) $imageBudgetUsd,
                'started_at' => CarbonImmutable::now(),
                // A restarted row must not look stale because of a heartbeat from an earlier run.
                'heartbeat_at' => null,
                'accounting_status' => 'unknown',
                'reservation_released_at' => null,
                // A new start of the row, atomically with the transition (docs/PROTOCOLS.md
                // section 9): new identity, and no earlier start's session can match it.
                'start_count' => $locked->start_count + 1,
                'start_attempts' => 0,
                'session_id' => null,
            ]);

            return true;
        }));
    }
}
