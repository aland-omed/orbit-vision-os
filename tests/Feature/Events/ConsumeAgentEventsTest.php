<?php

declare(strict_types=1);

use App\Modules\Events\Application\ConsumeAgentEvents;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Infrastructure\AgentEventStream;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Events\Infrastructure\OfficeEventBroadcast;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

beforeEach(function (): void {
    EventBus::fake([OfficeEventBroadcast::class]);
    $this->key = 'orbit:events:test:'.Str::uuid7();
    $this->stream = new AgentEventStream($this->key, 'laravel', 'test-consumer');
    $this->client = makeClient('Client A');
    $this->other = makeClient('Client B');
    $this->run = makeRun($this->client);
    $this->step = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'research', 'role_key' => 'researcher', 'status' => 'running', 'session_id' => 'sess-a']));
});

afterEach(function (): void {
    redisRaw(['DEL', $this->key, "{$this->key}:dead", "{$this->key}:not_ready"]);
});

function redisRaw(array $args): mixed
{
    return Redis::connection('streams')->client()->executeRaw($args);
}

function push(string $key, array $event): string
{
    return redisRaw(['XADD', $key, '*', 'event', json_encode($event)]);
}

function agentEvent(object $t, array $overrides = []): array
{
    return array_merge([
        'id' => (string) Str::uuid7(),
        'type' => 'tool.invoked',
        'occurred_at' => '2026-11-01T08:00:00.123456Z',
        'actor' => 'role:researcher',
        'summary' => 'Read the context pack',
        'payload' => ['tool' => 'mcp__orbit__context_read', 'ok' => true, 'duration_ms' => 42],
        'source' => 'agent_sdk_hook',
        'step_id' => $t->step->id,
        'session_id' => 'sess-a',
    ], $overrides);
}

function consume(AgentEventStream $stream): array
{
    return app(ConsumeAgentEvents::class)->handle($stream, blockMs: 0);
}

function deadReasons(string $key): array
{
    $dead = redisRaw(['XRANGE', "{$key}:dead", '-', '+']);

    return array_map(fn (array $e) => $e[1][3], is_array($dead) ? $dead : []);
}

function pendingCount(string $key): int
{
    return (int) redisRaw(['XPENDING', $key, 'laravel'])[0];
}

it('refuses an entry that claims a client or role, and takes them from the database', function (): void {
    // Claimed fields are not part of the stream contract: dead-lettered, never believed.
    push($this->key, agentEvent($this, ['role_key' => 'director', 'client_id' => $this->other->id]));
    expect(consume($this->stream))->toBe(['recorded' => 0, 'dead' => 1, 'retry' => 0])
        ->and(deadReasons($this->key)[0])->toBe('unexpected field role_key');

    push($this->key, agentEvent($this));
    expect(consume($this->stream))->toBe(['recorded' => 1, 'dead' => 0, 'retry' => 0]);
    $event = asOwner(fn () => Event::query()->sole());
    expect([$event->client_id, $event->run_id, $event->role_key, $event->step_id])->toBe([$this->client->id, $this->run->id, 'researcher', $this->step->id])
        ->and($event->payload)->toEqual(['tool' => 'mcp__orbit__context_read', 'ok' => true, 'duration_ms' => 42])
        ->and($event->occurred_at->format('Y-m-d\TH:i:s.u'))->toBe('2026-11-01T08:00:00.123456')
        ->and(pendingCount($this->key))->toBe(0);
});

it('stores and broadcasts a redelivered event once', function (): void {
    $event = agentEvent($this);
    push($this->key, $event);
    push($this->key, $event);

    expect(consume($this->stream)['recorded'])->toBe(2)
        ->and(asOwner(fn () => Event::query()->count()))->toBe(1);
    EventBus::assertDispatchedTimes(OfficeEventBroadcast::class, 1);
});

it('dead-letters entries that break the protocol or the trust rules, and acknowledges them', function (array $overrides, string $reason): void {
    push($this->key, agentEvent($this, $overrides));

    expect(consume($this->stream))->toBe(['recorded' => 0, 'dead' => 1, 'retry' => 0])
        ->and(deadReasons($this->key)[0])->toContain($reason)
        ->and(asOwner(fn () => Event::query()->count()))->toBe(0)
        ->and(pendingCount($this->key))->toBe(0);
})->with([
    'laravel-only lifecycle type' => [['type' => 'step.completed'], 'type is not an agent-emittable'],
    'step.started from an agent' => [['type' => 'step.started'], 'type is not an agent-emittable'],
    'run.created from an agent' => [['type' => 'run.created'], 'type is not an agent-emittable'],
    'human source' => [['source' => 'human'], 'source must be an agent source'],
    'actor of another role' => [['actor' => 'role:director'], 'actor must be role:researcher'],
    'user actor' => [['actor' => 'user:01a19a60-286c-72ab-983e-9f11ae128ea9'], 'actor must be role:researcher'],
    'codex event on a researcher step' => [['type' => 'codex.task.started', 'actor' => 'codex', 'source' => 'codex_sdk'], 'actor must be codex'],
    'wrong session' => [['session_id' => 'sess-b'], 'session_id does not match'],
    'unknown step' => [['step_id' => '01a19a60-286c-72ab-983e-9f11ae128ea9'], 'unknown step'],
    'array-typed type field' => [['type' => ['tool.invoked']], 'type must be a non-empty string'],
    'array-typed actor' => [['actor' => ['role:researcher']], 'actor must be a non-empty string'],
    'numeric summary' => [['summary' => 42], 'summary must be a non-empty string'],
    'list payload' => [['payload' => [1, 2, 3]], 'payload must be a JSON object'],
    'relative timestamp' => [['occurred_at' => 'tomorrow'], 'RFC 3339'],
    'future timestamp' => [['occurred_at' => '2099-01-01T00:00:00Z'], 'in the future'],
    'missing timestamp' => [['occurred_at' => null], 'occurred_at must be a non-empty string'],
    'non-uuid id' => [['id' => 'evt-1'], 'id must be a UUID'],
]);

it('rejects a step that does not belong to the given run', function (): void {
    push($this->key, agentEvent($this, ['run_id' => makeRun($this->other)->id]));

    expect(consume($this->stream)['dead'])->toBe(1)->and(deadReasons($this->key)[0])->toBe('step does not belong to run');
});

it('accepts only the Director session marker without a step, and gives it no client', function (): void {
    $base = ['type' => 'session.resumed', 'actor' => 'role:director', 'summary' => 'Director session resumed', 'source' => 'agent_sdk_stream', 'step_id' => null, 'session_id' => null];
    push($this->key, agentEvent($this, $base));
    push($this->key, agentEvent($this, [...$base, 'actor' => 'role:writer', 'role_key' => 'writer']));
    push($this->key, agentEvent($this, ['step_id' => null, 'role_key' => 'writer', 'actor' => 'role:writer']));
    push($this->key, agentEvent($this, ['step_id' => null, 'run_id' => $this->run->id]));

    expect(consume($this->stream))->toBe(['recorded' => 1, 'dead' => 3, 'retry' => 0]);
    $event = asOwner(fn () => Event::query()->sole());
    expect([$event->type->value, $event->client_id, $event->role_key])->toBe(['session.resumed', null, 'director']);
});

it('crashes on nothing: a batch with a poison entry still records the good ones', function (): void {
    redisRaw(['XADD', $this->key, '*', 'event', '{"type": {"nested": true}, "summary": [1]}']);
    redisRaw(['XADD', $this->key, '*', 'other', 'no event field']);
    push($this->key, agentEvent($this));

    expect(consume($this->stream))->toBe(['recorded' => 1, 'dead' => 2, 'retry' => 0]);
});

it('leaves an entry pending when the database is unavailable, then records it on redelivery', function (): void {
    $id = push($this->key, agentEvent($this));
    $holder = secondConnection();
    $holder->beginTransaction();
    $holder->select('select pg_advisory_xact_lock(?)', [RecordEvent::ORDER_LOCK]);
    DB::statement("set lock_timeout = '150ms'");
    try {
        expect(consume($this->stream))->toBe(['recorded' => 0, 'dead' => 0, 'retry' => 1])
            ->and(pendingCount($this->key))->toBe(1);
    } finally {
        $holder->rollBack();
        $holder->disconnect();
        DB::statement('reset lock_timeout');
    }

    redisRaw(['XCLAIM', $this->key, 'laravel', 'test-consumer', '0', $id, 'IDLE', (string) (ConsumeAgentEvents::STALE_MS + 1000)]);
    expect(consume($this->stream))->toBe(['recorded' => 1, 'dead' => 0, 'retry' => 0])
        ->and(pendingCount($this->key))->toBe(0);
});

it('dead-letters an entry that keeps failing after the delivery limit', function (): void {
    $id = push($this->key, agentEvent($this));
    $this->stream->ensureGroup();
    $this->stream->readNew(10, 0); // delivered once, not acknowledged
    redisRaw(['XCLAIM', $this->key, 'laravel', 'test-consumer', '0', $id, 'IDLE', (string) (ConsumeAgentEvents::STALE_MS + 1000), 'RETRYCOUNT', (string) ConsumeAgentEvents::MAX_DELIVERIES]);

    $holder = secondConnection();
    $holder->beginTransaction();
    $holder->select('select pg_advisory_xact_lock(?)', [RecordEvent::ORDER_LOCK]);
    DB::statement("set lock_timeout = '150ms'");
    try {
        expect(consume($this->stream))->toBe(['recorded' => 0, 'dead' => 1, 'retry' => 0]);
    } finally {
        $holder->rollBack();
        $holder->disconnect();
        DB::statement('reset lock_timeout');
    }
    expect(deadReasons($this->key)[0])->toStartWith('gave up after 5 deliveries')
        ->and(pendingCount($this->key))->toBe(0);
});

it('reclaims entries a crashed consumer read but never acknowledged', function (): void {
    $id = push($this->key, agentEvent($this));
    $crashed = new AgentEventStream($this->key, 'laravel', 'crashed-consumer');
    $crashed->ensureGroup();
    expect($crashed->readNew(10, 0))->toHaveCount(1);

    expect(consume($this->stream)['recorded'])->toBe(0); // not stale yet
    redisRaw(['XCLAIM', $this->key, 'laravel', 'crashed-consumer', '0', $id, 'IDLE', (string) (ConsumeAgentEvents::STALE_MS + 1000)]);

    expect(consume($this->stream)['recorded'])->toBe(1);
});

it('trims acknowledged entries from the stream', function (): void {
    foreach (range(1, 5) as $_) {
        push($this->key, agentEvent($this));
    }
    consume($this->stream);

    expect((int) redisRaw(['XLEN', $this->key]))->toBeLessThanOrEqual(1);
});

it('raises Redis errors instead of treating them as an empty batch', function (): void {
    redisRaw(['SET', $this->key, 'not a stream']);

    expect(fn () => consume($this->stream))->toThrow(RuntimeException::class, 'WRONGTYPE');
});

it('retries an event that arrives before its step has a session, instead of dead-lettering it', function (): void {
    asOwner(fn () => $this->step->update(['session_id' => null]));
    push($this->key, agentEvent($this));

    expect(consume($this->stream))->toBe(['recorded' => 0, 'dead' => 0, 'retry' => 1])
        ->and(pendingCount($this->key))->toBe(1);
});

it('replays dead letters once the cause is fixed', function (): void {
    push($this->key, agentEvent($this, ['session_id' => 'sess-new']));
    expect(consume($this->stream)['dead'])->toBe(1);

    asOwner(fn () => $this->step->update(['session_id' => 'sess-new'])); // the cause: session recorded late
    expect($this->stream->replayDead(10))->toBe(1)
        ->and(deadReasons($this->key))->toBe([])
        ->and(consume($this->stream)['recorded'])->toBe(1);
});

it('retries an early event quickly once its step session is stored, without using up deliveries', function (): void {
    $early = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'early', 'role_key' => 'researcher', 'status' => 'running']));
    push($this->key, agentEvent($this, ['step_id' => $early->id, 'session_id' => 'sess-early']));
    $consume = fn () => app(ConsumeAgentEvents::class)->handle($this->stream, blockMs: 0, fastRetryMs: 0);

    // Not ready: retried on the fast path, delivery count unchanged across fast retries.
    expect($consume())->toBe(['recorded' => 0, 'dead' => 0, 'retry' => 1])
        ->and($consume())->toBe(['recorded' => 0, 'dead' => 0, 'retry' => 1])
        ->and((int) redisRaw(['XPENDING', $this->key, 'laravel', '-', '+', '1'])[0][3])->toBe(1);

    // The session is stored: the next fast claim records it, in well under the 60 s stale window.
    asOwner(fn () => RunStep::query()->whereKey($early->id)->update(['session_id' => 'sess-early']));
    expect($consume())->toBe(['recorded' => 1, 'dead' => 0, 'retry' => 0])
        ->and(pendingCount($this->key))->toBe(0)
        ->and((int) redisRaw(['HLEN', $this->stream->notReadyKey()]))->toBe(0);
});

it('hands an early event back to the normal path after the fast retries', function (): void {
    $early = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'early', 'role_key' => 'researcher', 'status' => 'running']));
    $id = push($this->key, agentEvent($this, ['step_id' => $early->id, 'session_id' => 'sess-early']));
    $consume = fn () => app(ConsumeAgentEvents::class)->handle($this->stream, blockMs: 0, fastRetryMs: 0);
    foreach (range(1, ConsumeAgentEvents::FAST_RETRIES + 1) as $_) {
        $consume();
    }
    // Past the fast tries: no longer claimed quickly; it waits for the stale window like any retry.
    expect($consume())->toBe(['recorded' => 0, 'dead' => 0, 'retry' => 0]);
    redisRaw(['XCLAIM', $this->key, 'laravel', 'test-consumer', '0', $id, 'IDLE', (string) (ConsumeAgentEvents::STALE_MS + 1000), 'RETRYCOUNT', (string) ConsumeAgentEvents::MAX_DELIVERIES]);
    expect($consume())->toBe(['recorded' => 0, 'dead' => 1, 'retry' => 0])
        ->and(deadReasons($this->key)[0])->toStartWith('gave up after 5 deliveries');
    redisRaw(['DEL', $this->stream->notReadyKey()]);
});
