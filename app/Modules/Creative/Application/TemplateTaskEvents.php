<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use Ramsey\Uuid\Uuid;

/**
 * `codex.task.*` events of a template task (docs/PROTOCOLS.md). Recorded by Laravel from facts it verified
 * (the real diff, the worker's reported usage); the id is derived from the task and the event name, so a retried
 * job records each event once.
 */
final readonly class TemplateTaskEvents
{
    public function __construct(private RecordEvent $events) {}

    /** @param array<string, mixed> $payload */
    public function record(TemplateTask $task, EventType $type, string $summary, array $payload = [], EventSource $source = EventSource::Laravel, string $name = ''): void
    {
        $this->events->handle(new EventData(
            type: $type,
            actor: 'codex',
            summary: mb_substr($summary, 0, 200),
            source: $source,
            payload: ['task_id' => $task->id, 'kind' => $task->kind, 'template_key' => $task->template_key] + $payload,
            roleKey: 'template_studio',
            clientId: $task->client_id === null ? null : ClientId::fromString($task->client_id),
            id: Uuid::uuid5(Uuid::NAMESPACE_URL, "orbit:codex:{$task->id}:{$type->value}:{$name}")->toString(),
        ));
    }
}
