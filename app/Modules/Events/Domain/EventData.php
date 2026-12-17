<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

use App\Modules\Shared\Domain\ClientId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * One event to record. Construction validates the protocol rules; the id makes recording
 * idempotent (a redelivered event with the same id is stored once).
 */
final readonly class EventData
{
    public const MAX_PAYLOAD_BYTES = 65_536;

    /** @param array<string, mixed> $payload */
    public function __construct(
        public EventType $type,
        public string $actor,
        public string $summary,
        public EventSource $source,
        public array $payload = [],
        public ?string $runId = null,
        public ?string $stepId = null,
        public ?string $roleKey = null,
        public ?ClientId $clientId = null,
        public ?CarbonImmutable $occurredAt = null,
        public ?string $id = null,
    ) {
        if (preg_match('/^(role:[a-z_]+|user:[0-9a-f-]{36}|system|codex)$/', $actor) !== 1) {
            throw new InvalidArgumentException("Invalid actor {$actor}.");
        }
        if ($summary === '' || mb_strlen($summary) > 200) {
            throw new InvalidArgumentException('Summary must be 1 to 200 characters.');
        }
        foreach (['run' => $runId, 'step' => $stepId, 'event' => $id] as $name => $value) {
            if ($value !== null && ! Str::isUuid($value)) {
                throw new InvalidArgumentException("{$name} id must be a UUID.");
            }
        }
        if ($roleKey !== null && preg_match('/^[a-z_]{1,64}$/', $roleKey) !== 1) {
            throw new InvalidArgumentException('role_key must be lowercase snake case.');
        }
        if (strlen((string) json_encode($payload)) > self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Payload exceeds 64 KB.');
        }
    }
}
