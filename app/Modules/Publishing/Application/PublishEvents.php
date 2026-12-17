<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Application;

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Domain\EventIds;

/** Records `publish.*` facts. The id derives from the publication and the fact, so a repeat records once. */
final readonly class PublishEvents
{
    public function __construct(private RecordEvent $record) {}

    /** @param  array<string, mixed>  $payload */
    public function record(Publication $p, EventType $type, string $summary, array $payload = [], string $actor = 'system', string $discriminator = ''): void
    {
        $this->record->handle(new EventData(
            type: $type,
            actor: $actor,
            summary: mb_substr($summary, 0, 200),
            source: EventSource::Laravel,
            payload: ['publication_id' => $p->id, 'platform' => $p->platform, 'mode' => $p->mode ?? 'pending'] + $payload,
            clientId: ClientId::fromString($p->client_id),
            id: EventIds::for("publication:{$p->id}", $type->value.($discriminator === '' ? '' : ":{$discriminator}")),
        ));
    }
}
