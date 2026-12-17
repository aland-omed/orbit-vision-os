<?php

declare(strict_types=1);

namespace App\Modules\Costs\Application;

use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Appends a ledger row and refreshes the step's and run's `cost_usd` from the ledger, in one
 * transaction. The step and run rows are locked first (step, then run, `FOR NO KEY UPDATE`, which
 * does not conflict with the key-share locks taken by inserting child rows such as a recovered
 * attempt), so concurrent cost writes for the same run serialize and each recomputation sees every
 * committed row.
 *
 * Idempotent: an idempotency key already in the ledger with the same content changes nothing; the
 * same key with different content is an IdempotencyConflict. The client and run are taken from the
 * step (or run) row, never from the caller.
 */
final readonly class RecordCost
{
    public function __construct(private DatabaseScope $scope) {}

    public function handle(CostEntry $entry): CostLedgerEntry
    {
        return DB::transaction(fn (): CostLedgerEntry => $this->scope->runAsOwner(function () use ($entry): CostLedgerEntry {
            [$step, $run] = $this->lockOwners($entry);

            $inserted = DB::table('cost_ledger')->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'provider' => $entry->provider,
                'model' => $entry->model,
                'operation' => $entry->operation,
                'input_tokens' => $entry->inputTokens,
                'output_tokens' => $entry->outputTokens,
                'cache_read_tokens' => $entry->cacheReadTokens,
                'cache_write_tokens' => $entry->cacheWriteTokens,
                'images' => $entry->images,
                'usd_estimate' => (string) $entry->usdEstimate,
                'run_id' => $run?->id,
                'step_id' => $step?->id,
                'client_id' => $run->client_id ?? $entry->clientId,
                'idempotency_key' => $entry->idempotencyKey,
                // UTC with microseconds: a Carbon binding would drop both offset and microseconds.
                'occurred_at' => ($entry->occurredAt ?? CarbonImmutable::now())->utc()->format('Y-m-d H:i:s.u\Z'),
            ]);
            $row = CostLedgerEntry::query()->where('idempotency_key', $entry->idempotencyKey)->sole();
            if ($inserted === 0) {
                $this->assertSame($row, $entry, $step, $run);

                return $row;
            }

            if ($step !== null) {
                RunStep::query()->whereKey($step->id)->update([
                    'cost_usd' => DB::raw('(select coalesce(sum(usd_estimate), 0) from cost_ledger where step_id = run_steps.id)'),
                ]);
                $this->warnOnOvershoot($step->id);
            }
            if ($run !== null) {
                WorkflowRun::query()->whereKey($run->id)->update([
                    'cost_usd' => DB::raw('(select coalesce(sum(usd_estimate), 0) from cost_ledger where run_id = workflow_runs.id)'),
                ]);
            }

            return $row;
        }));
    }

    /** @return array{0: ?RunStep, 1: ?WorkflowRun} */
    private function lockOwners(CostEntry $entry): array
    {
        if ($entry->stepId !== null) {
            $step = RunStep::query()->lock('for no key update')->find($entry->stepId);
            if ($step === null) {
                throw new InvalidArgumentException('Unknown step for cost entry.');
            }

            return [$step, WorkflowRun::query()->lock('for no key update')->findOrFail($step->run_id)];
        }
        if ($entry->runId !== null) {
            $run = WorkflowRun::query()->lock('for no key update')->find($entry->runId);
            if ($run === null) {
                throw new InvalidArgumentException('Unknown run for cost entry.');
            }

            return [null, $run];
        }

        // Agency-level spend (for example a Director turn outside any run).
        return [null, null];
    }

    private function assertSame(CostLedgerEntry $row, CostEntry $entry, ?RunStep $step, ?WorkflowRun $run): void
    {
        $same = $row->provider === $entry->provider && $row->model === $entry->model && $row->operation === $entry->operation
            && Usd::of((string) $row->usd_estimate)->amount === $entry->usdEstimate->amount
            && $row->step_id === $step?->id && $row->run_id === $run?->id;
        if (! $same) {
            Log::error('cost idempotency key reused for a different operation', ['idempotency_key' => $entry->idempotencyKey, 'step_id' => $step?->id]);
            throw new IdempotencyConflict("Idempotency key {$entry->idempotencyKey} was recorded for a different operation.");
        }
    }

    /** The SDK can overshoot maxBudgetUsd; budgets stay exact because they read the ledger, but say so. */
    private function warnOnOvershoot(string $stepId): void
    {
        $s = RunStep::query()->findOrFail($stepId);
        if ($s->max_budget_usd === null) {
            return;
        }
        $ceiling = Usd::of((string) $s->max_budget_usd)->plus(Usd::of((string) $s->image_budget_usd));
        if (Usd::of((string) $s->cost_usd)->greaterThan($ceiling)) {
            Log::warning('step spend exceeded its reserved ceiling', ['step_id' => $s->id, 'run_id' => $s->run_id, 'client_id' => $s->client_id, 'spent_usd' => $s->cost_usd, 'ceiling_usd' => (string) $ceiling]);
        }
    }
}
