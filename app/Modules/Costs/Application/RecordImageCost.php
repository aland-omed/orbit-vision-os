<?php

declare(strict_types=1);

namespace App\Modules\Costs\Application;

use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Shared\Contracts\ImageRecordPayload;

/** Ledger row for one Images API call reported by the image tool (estimate from usage tokens). */
final readonly class RecordImageCost
{
    public function __construct(private RecordCost $record) {}

    /** @param Usd|null $usd Laravel's own cost from the usage; the agent's figure is only a cross-check */
    public function handle(ImageRecordPayload $payload, ?Usd $usd = null): CostLedgerEntry
    {
        return $this->record->handle(new CostEntry(
            provider: 'openai',
            model: $payload->model,
            operation: $payload->operation,
            usdEstimate: $usd ?? $payload->usdEstimate,
            idempotencyKey: $payload->idempotencyKey,
            stepId: $payload->stepId,
            inputTokens: $payload->inputTokens,
            outputTokens: $payload->outputTokens,
            images: $payload->images,
        ));
    }
}
