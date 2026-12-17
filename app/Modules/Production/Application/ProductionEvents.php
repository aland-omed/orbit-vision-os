<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Domain\EventIds;

/** Records the production facts the office may show (docs/PROTOCOLS.md "Phase 4 production events"). */
final readonly class ProductionEvents
{
    public function __construct(private RecordEvent $record) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  string|null  $dedupe  a stable subject so a replayed action records the fact once
     */
    public function record(EventType $type, string $actor, string $summary, string $clientId, array $payload, ?string $runId = null, ?string $stepId = null, ?string $roleKey = null, ?string $dedupe = null): void
    {
        $this->record->handle(new EventData(
            type: $type,
            actor: $actor,
            summary: mb_substr($summary, 0, 200),
            source: EventSource::Laravel,
            payload: $payload,
            runId: $runId,
            stepId: $stepId,
            roleKey: $roleKey,
            clientId: ClientId::fromString($clientId),
            id: $dedupe === null ? null : EventIds::for($dedupe, $type->value),
        ));
    }
}
