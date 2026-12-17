<?php

declare(strict_types=1);

namespace App\Modules\Events\Application;

use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Events\Domain\StepNotReady;
use App\Modules\Events\Infrastructure\AgentEventStream;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;
use TypeError;
use ValueError;

/**
 * Moves one batch from the agent event stream into `events`.
 *
 * Delivery: an entry is acknowledged only after it is persisted or dead-lettered; entries left
 * unacknowledged for STALE_MS are reclaimed, and an entry delivered MAX_DELIVERIES times is
 * dead-lettered so a poison entry cannot loop forever. Event ids make persistence idempotent.
 *
 * Trust: nothing in an entry is believed. Client, run and role come from the `run_steps` row; the
 * entry must name that step's session and its actor must be the step's role. Without a step only
 * the Director's `session.resumed` is accepted.
 */
final readonly class ConsumeAgentEvents
{
    public const STALE_MS = 60_000;

    public const MAX_DELIVERIES = 5;

    /** The keys of a stream entry's `event` object (docs/PROTOCOLS.md section 1, Stream). */
    public const EVENT_KEYS = ['id', 'type', 'occurred_at', 'run_id', 'step_id', 'session_id', 'actor', 'summary', 'payload', 'source'];

    /**
     * An entry that arrives before Laravel stored its step's session (StepNotReady) is retried
     * after FAST_RETRY_MS instead of STALE_MS, up to FAST_RETRIES times, without using up its
     * deliveries; then the normal path (STALE_MS, MAX_DELIVERIES, dead letter) takes over.
     */
    public const FAST_RETRY_MS = 1_500;

    public const FAST_RETRIES = 10;

    /** Producers stamp occurred_at; more than this ahead of our clock is refused. */
    public const MAX_CLOCK_SKEW_SECONDS = 300;

    public function __construct(private RecordEvent $record, private DatabaseScope $scope) {}

    /**
     * @return array{recorded: int, dead: int, retry: int}
     *
     * @throws Throwable when the database is unreachable: nothing is claimed, so an outage does not
     *                   use up deliveries; the command backs off and retries.
     */
    public function handle(AgentEventStream $stream, int $count = 100, int $blockMs = 0, int $fastRetryMs = self::FAST_RETRY_MS): array
    {
        DB::select('select 1');
        $stream->ensureGroup();
        $fast = $stream->claimNotReady($fastRetryMs, self::FAST_RETRIES, $count);
        $fastIds = array_column($fast, 'id');
        $stale = array_values(array_filter($stream->claimStale(self::STALE_MS, $count), fn (array $e): bool => ! in_array($e['id'], $fastIds, true)));
        $reclaimed = [...$fast, ...$stale];
        // Reclaimed work is processed right away; only an idle consumer waits for new entries, and
        // not longer than the fast retry when an early entry is waiting for its step.
        $block = $reclaimed !== [] ? 0 : ($stream->hasNotReady() ? min($blockMs, $fastRetryMs) : $blockMs);
        $entries = [...$reclaimed, ...$stream->readNew($count, $block)];
        $stats = ['recorded' => 0, 'dead' => 0, 'retry' => 0];

        foreach ($entries as $entry) {
            $id = $entry['id'];
            try {
                $this->recordEntry($entry['fields']);
                $stream->ack($id);
                $stats['recorded']++;
            } catch (StepNotReady $e) {
                // Early: the step's session is not stored yet. Retry soon, a bounded number of times.
                if ($entry['deliveries'] < self::MAX_DELIVERIES && $stream->markNotReady($id) <= self::FAST_RETRIES) {
                    $stats['retry']++;

                    continue;
                }
                if ($entry['deliveries'] >= self::MAX_DELIVERIES) {
                    $this->deadLetter($stream, $entry, 'gave up after '.self::MAX_DELIVERIES.' deliveries: '.$e->getMessage());
                    $stats['dead']++;
                } else {
                    $stats['retry']++;
                }
            } catch (InvalidArgumentException|TypeError|ValueError $e) {
                $this->deadLetter($stream, $entry, $e->getMessage());
                $stats['dead']++;
            } catch (Throwable $e) {
                // Infrastructure trouble (database, Redis): leave it pending for a retry, unless it
                // has already been delivered too often.
                if ($entry['deliveries'] >= self::MAX_DELIVERIES) {
                    $this->deadLetter($stream, $entry, 'gave up after '.self::MAX_DELIVERIES.' deliveries: '.$e->getMessage());
                    $stats['dead']++;
                } else {
                    $stats['retry']++;
                    Log::error('agent event not persisted', ['stream_id' => $id, 'deliveries' => $entry['deliveries'], 'exception' => $e::class, 'code' => (string) $e->getCode()]);
                }
            }
        }

        if ($entries !== []) {
            $stream->trim();
        }

        return $stats;
    }

    /**
     * One stream entry through the same trust checks and recording as a consumed one. Used by the
     * loop above and by the local office test endpoint, which plays the agent service.
     *
     * @param  array<string, string>  $fields
     *
     * @throws InvalidArgumentException|StepNotReady when the entry is not acceptable
     */
    public function recordEntry(array $fields): Event
    {
        return $this->record->handle($this->parse($fields));
    }

    /** @param array{id: string, fields: array<string, string>, deliveries: int} $entry */
    private function deadLetter(AgentEventStream $stream, array $entry, string $reason): void
    {
        $stream->deadLetter($entry['id'], $entry['fields'], $reason); // throws if Redis refuses: no ack then
        $stream->ack($entry['id']);
        Log::warning('agent event dead-lettered', ['stream_id' => $entry['id'], 'reason' => $reason]);
    }

    /** @param array<string, string> $fields */
    private function parse(array $fields): EventData
    {
        $raw = json_decode($fields['event'] ?? '', true);
        if (! is_array($raw) || array_is_list($raw)) {
            throw new InvalidArgumentException('entry has no JSON object in `event`');
        }
        // Exactly the stream contract's keys (shared fixtures, contracts/fixtures/agent_event*.json):
        // a claimed client, role or anything else is refused, not silently ignored.
        $extra = array_diff(array_keys($raw), self::EVENT_KEYS);
        if ($extra !== []) {
            throw new InvalidArgumentException('unexpected field '.mb_substr((string) reset($extra), 0, 64));
        }
        $str = static function (string $key, bool $required = true) use ($raw): ?string {
            $value = $raw[$key] ?? null;
            if ($value === null && ! $required) {
                return null;
            }
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException("{$key} must be a non-empty string");
            }

            return $value;
        };

        $type = EventType::tryFrom((string) $str('type'));
        if ($type === null || ! $type->isAgentEmittable()) {
            throw new InvalidArgumentException('type is not an agent-emittable event type');
        }
        $source = EventSource::tryFrom((string) $str('source'));
        if ($source === null || ! $source->isAgent()) {
            throw new InvalidArgumentException('source must be an agent source');
        }
        $actor = (string) $str('actor');
        $eventId = (string) $str('id');
        if (! Str::isUuid($eventId)) {
            throw new InvalidArgumentException('id must be a UUID');
        }
        $occurredAt = $this->timestamp((string) $str('occurred_at'));
        $payload = $raw['payload'] ?? [];
        if (! is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            throw new InvalidArgumentException('payload must be a JSON object');
        }
        $summary = (string) $str('summary');

        $stepId = $str('step_id', required: false);
        [$runId, $roleKey, $clientId] = $stepId === null
            ? $this->agencyLevel($type, $actor)
            : $this->ownedByStep($type, $actor, $stepId, $str('run_id', required: false), $str('session_id', required: false));

        return new EventData(
            type: $type,
            actor: $actor,
            summary: $summary,
            source: $source,
            payload: $payload,
            runId: $runId,
            stepId: $stepId === null ? null : strtolower($stepId),
            roleKey: $roleKey,
            clientId: $clientId,
            occurredAt: $occurredAt,
            id: strtolower($eventId),
        );
    }

    private function timestamp(string $value): CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            throw new InvalidArgumentException('occurred_at must be an RFC 3339 timestamp');
        }
        $at = CarbonImmutable::parse($value);
        if ($at->greaterThan(CarbonImmutable::now()->addSeconds(self::MAX_CLOCK_SKEW_SECONDS))) {
            throw new InvalidArgumentException('occurred_at is in the future');
        }

        return $at;
    }

    /** @return array{0: null, 1: string, 2: null} */
    private function agencyLevel(EventType $type, string $actor): array
    {
        // Only the Director's session marker exists outside a step. It sets no role state.
        if ($type !== EventType::SessionResumed || $actor !== 'role:director') {
            throw new InvalidArgumentException('only role:director session.resumed may be sent without a step');
        }

        return [null, 'director', null];
    }

    /** @return array{0: string, 1: string, 2: ?ClientId} */
    private function ownedByStep(EventType $type, string $actor, string $stepId, ?string $runId, ?string $sessionId): array
    {
        if (! Str::isUuid($stepId) || ($runId !== null && ! Str::isUuid($runId))) {
            throw new InvalidArgumentException('step_id and run_id must be UUIDs');
        }
        if ($type === EventType::SessionResumed) {
            throw new InvalidArgumentException('session.resumed is not a step event');
        }

        // Database errors here are infrastructure trouble and propagate as retryable.
        $step = $this->scope->runAsOwner(fn (): ?RunStep => RunStep::query()->find(strtolower($stepId)));
        if ($step === null) {
            throw new InvalidArgumentException('unknown step');
        }
        if ($runId !== null && strtolower($runId) !== $step->run_id) {
            throw new InvalidArgumentException('step does not belong to run');
        }
        if ($step->session_id === null) {
            // Laravel stores the session when it accepts the agent's start; an early event retries.
            throw new StepNotReady('step has no session yet');
        }
        if ($sessionId === null || ! hash_equals($step->session_id, $sessionId)) {
            throw new InvalidArgumentException('session_id does not match the step session');
        }
        $expectedActor = $type->isCodex() ? 'codex' : "role:{$step->role_key}";
        if ($actor !== $expectedActor || ($type->isCodex() && $step->role_key !== 'template_studio')) {
            throw new InvalidArgumentException("actor must be {$expectedActor} for this step");
        }

        return [$step->run_id, $step->role_key, $step->client_id === null ? null : ClientId::fromString($step->client_id)];
    }
}
