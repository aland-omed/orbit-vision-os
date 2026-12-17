<?php

declare(strict_types=1);

namespace App\Modules\Ads\Application;

use App\Modules\Ads\Infrastructure\AdChange;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Domain\EventIds;

/** Records `ads.*` facts, once per change and fact. */
final readonly class AdEvents
{
    public function __construct(private RecordEvent $record) {}

    /** @param  array<string, mixed>  $extra */
    public function record(AdChange $c, EventType $type, string $summary, string $actor = 'system', array $extra = []): void
    {
        $this->record->handle(new EventData(
            type: $type, actor: $actor, summary: mb_substr($summary, 0, 200), source: EventSource::Laravel,
            payload: ['ad_change_id' => $c->id, 'campaign_id' => $c->campaign_id, 'kind' => $c->kind] + $extra,
            clientId: ClientId::fromString($c->client_id), id: EventIds::for("ad_change:{$c->id}", $type->value),
        ));
    }
}
