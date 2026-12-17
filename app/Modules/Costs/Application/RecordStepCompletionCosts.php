<?php

declare(strict_types=1);

namespace App\Modules\Costs\Application;

use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Policy\Application\ExecutionReservations;
use App\Modules\Shared\Contracts\StepCompletePayload;
use App\Modules\Workflows\Infrastructure\RunStep;

/**
 * Ledger rows from an Agent SDK completion payload: one row per model in `modelUsage`, carrying
 * the SDK's `costUSD` estimate (labeled as an estimate; reconciled weekly). If the SDK's total is
 * higher than the per-model sum (including an empty map), the remainder is recorded as an
 * `agent.step.unattributed` row, so budgets never under-count.
 *
 * Keys use the SDK session id that produced the payload, so a retried completion is recorded once
 * and a new attempt (a new session) is recorded again.
 */
final readonly class RecordStepCompletionCosts
{
    public function __construct(private RecordCost $record, private ExecutionReservations $reservations) {}

    /** @return list<CostLedgerEntry> */
    public function handle(RunStep $step, StepCompletePayload $payload): array
    {
        $prefix = "step:{$step->id}:session:{$payload->sessionId}";
        $rows = [];
        $attributed = Usd::zero();
        foreach ($payload->modelUsage as $usage) {
            $attributed = $attributed->plus($usage->costUsd);
            $rows[] = $this->record->handle(new CostEntry(
                provider: 'anthropic',
                model: $usage->model,
                operation: 'agent.step',
                usdEstimate: $usage->costUsd,
                idempotencyKey: "{$prefix}:model:{$usage->model}",
                stepId: $step->id,
                inputTokens: $usage->inputTokens,
                outputTokens: $usage->outputTokens,
                cacheReadTokens: $usage->cacheReadTokens,
                cacheWriteTokens: $usage->cacheWriteTokens,
            ));
        }

        $remainder = $payload->totalCostUsdEstimate->minusFloorZero($attributed);
        if (! $remainder->isZero()) {
            $rows[] = $this->record->handle(new CostEntry(
                provider: 'anthropic',
                model: null,
                operation: 'agent.step.unattributed',
                usdEstimate: $remainder,
                idempotencyKey: "{$prefix}:unattributed",
                stepId: $step->id,
            ));
        }

        $this->reservations->settleStep($step, $payload->sessionId, 'estimated');

        return $rows;
    }
}
