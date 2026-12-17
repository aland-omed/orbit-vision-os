<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/director.php';

use App\Modules\Approvals\Application\OpenApproval;
use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Director\Application\ConsumeDirectorDeltas;
use App\Modules\Director\Application\DirectorCards;
use App\Modules\Director\Application\DirectorDeltas;
use App\Modules\Director\Domain\DirectorAgent;
use App\Modules\Director\Domain\DirectorTurnAccepted;
use App\Modules\Director\Domain\TurnRefused;
use App\Modules\Director\Infrastructure\DirectorDeltaStream;
use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Events\Application\SetAiPaused;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Contracts\DirectorTurnStartPayload;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Domain\AgentService\InterruptResult;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Regression tests for the security review of phase-1/director-approval-backend: one block per
 * finding (docs/evidence/phase-1/director/review.md).
 */

beforeEach(function (): void {
    Queue::fake();
    fakeAgent();
    [$this->director, $this->broadcasts] = directorFakes();
    app(LoadWorkflowDefinitions::class)->handle();
    $this->owner = directorUser();
    $this->client = makeClient('Review Client');
});

/** @return array{0: string, 1: string} */
function srTurn(object $t, string $key = 'sr-turn', $user = null): array
{
    $turnId = directorTurn($user ?? $t->owner, 'Review', $key)->assertCreated()->json('data.turn.id');

    return [$turnId, directorJwt($t->director, $turnId)];
}

function srCall(string $method, string $uri, string $jwt, array $body = [], ?string $key = null): TestResponse
{
    return test()->flushHeaders()->json($method, $uri, $body, ['Authorization' => "Bearer {$jwt}"] + ($key === null ? [] : ['Idempotency-Key' => $key]));
}

function srRunBody(object $t): array
{
    return ['definition_key' => 'occasion_brief', 'client_id' => $t->client->id, 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']];
}

function srPause(bool $paused): void
{
    asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => $paused]]));
}

function srRevoked(string $turnId): bool
{
    return asOwner(fn () => CapabilityToken::query()->where('director_turn_id', $turnId)->whereNull('revoked_at')->doesntExist());
}

describe('M1: the global pause reaches the Director', function (): void {
    it('ends a new turn with an ai_paused card and sends nothing while paused', function (): void {
        srPause(true);
        $turn = directorTurn($this->owner)->assertCreated()->json('data.turn');
        expect([$turn['status'], $turn['cards'][0]['code'], $turn['cards'][0]['test_mode']])->toBe(['unavailable', 'ai_paused', false])
            ->and($this->director->starts)->toBe([])
            ->and(asOwner(fn () => CapabilityToken::query()->whereNotNull('director_turn_id')->count()))->toBe(0);
    });

    it('interrupts open turns and revokes their tokens when all AI is paused', function (): void {
        [$turnId, $jwt] = srTurn($this);
        app(SetAiPaused::class)->handle(true, $this->owner);

        $turn = directorTurnRow($this->owner, $turnId);
        expect([$turn->status, $turn->error['code']])->toBe(['interrupted', 'ai_paused'])
            ->and(srRevoked($turnId))->toBeTrue()
            ->and(end($this->broadcasts->sent)['delta'])->toMatchArray(['turn_id' => $turnId, 'type' => 'status', 'status' => 'interrupted']);
        srCall('GET', '/internal/v1/roles', $jwt)->assertUnauthorized();
    });

    it('refuses run_create and approval_request while paused, and allows run_stop', function (): void {
        [, $jwt] = srTurn($this);
        $run = makeRun($this->client);
        $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'assess', 'role_key' => 'strategist', 'status' => 'completed', 'awaiting_approval_kind' => 'brief']));
        $approval = asOwner(fn () => app(OpenApproval::class)->handle($step, 'brief')[0]);
        srPause(true);

        srCall('POST', '/internal/v1/runs', $jwt, srRunBody($this), 'c')->assertStatus(409)->assertJsonPath('error.code', 'paused');
        srCall('POST', '/internal/v1/approvals/request', $jwt, ['approval_id' => $approval->id])->assertStatus(409)->assertJsonPath('error.code', 'paused');
        srCall('POST', "/internal/v1/runs/{$run->id}/stop", $jwt, [], 's')->assertOk()->assertJsonPath('data.status', 'cancelled');
    });
});

describe('director delta consumer', function (): void {
    beforeEach(function (): void {
        config(['orbit.director.stream_prefix' => 'orbit:test:director:'.bin2hex(random_bytes(4)).':']);
        $this->stream = DirectorDeltaStream::fromConfig('test-consumer');
        [$this->turnId] = srTurn($this);
        $this->broadcasts->sent = [];
    });

    afterEach(function (): void {
        directorRedis(['DEL', $this->stream->key($this->owner->id), $this->stream->deadKey()]);
    });

    $add = function (array $delta): string {
        return directorRedis(['XADD', test()->stream->key(test()->owner->id), '*', 'delta', json_encode($delta)]);
    };
    $delta = fn (string $turnId, int $seq, string $type, array $body): array => ['id' => (string) Str::uuid7(), 'turn_id' => $turnId, 'seq' => $seq, 'type' => $type] + $body;
    $result = ['num_turns' => 2, 'total_cost_usd_estimate' => 0.25, 'model' => 'claude-opus-5-5', 'stop_reason' => 'interrupted'];

    it('M3: records the spend of a done delta for a turn that already ended, without changing it or broadcasting', function () use ($add, $delta, $result): void {
        test()->actingAs($this->owner)->postJson('/api/v1/director/interrupt', [], ['Idempotency-Key' => 'i']);
        $this->broadcasts->sent = [];
        $add($delta($this->turnId, 1, 'done', ['result' => $result]));

        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0)['applied'])->toBe(1)
            ->and(directorTurnRow($this->owner, $this->turnId)->status)->toBe('interrupted')
            ->and($this->broadcasts->sent)->toBe([])
            ->and((string) asOwner(fn () => CostLedgerEntry::query()->where('idempotency_key', "director:{$this->turnId}")->sole()->usd_estimate))->toBe('0.250000');
    });

    it('M3: records the spend carried by an error delta', function () use ($add, $delta, $result): void {
        $add($delta($this->turnId, 1, 'error', ['error' => ['code' => 'max_budget', 'message' => 'x'], 'result' => $result + ['stop_reason' => 'max_budget']]));
        app(ConsumeDirectorDeltas::class)->handle($this->stream, 0);
        expect(directorTurnRow($this->owner, $this->turnId)->status)->toBe('failed')
            ->and(asOwner(fn () => CostLedgerEntry::query()->where('idempotency_key', "director:{$this->turnId}")->count()))->toBe(1);
    });

    it('L9: dead-letters a delta field over 32 KB before decoding it', function (): void {
        directorRedis(['XADD', $this->stream->key($this->owner->id), '*', 'delta', str_repeat('x', ConsumeDirectorDeltas::MAX_FIELD_BYTES + 1)]);
        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0)['dead'])->toBe(1);
        $dead = directorRedis(['XRANGE', $this->stream->deadKey(), '-', '+']);
        expect($dead[0][1][array_search('reason', $dead[0][1], true) + 1])->toBe('delta over 32768 bytes');
    });

    it('L9: splits a long Sorani text chunk into parts that fit one publish each', function () use ($add, $delta): void {
        $text = str_repeat('ئەم هەفتەیە توێژەر کار دەکات. ', 130); // about 3,900 characters, ~6 bytes each once escaped
        $add($delta($this->turnId, 1, 'text', ['text' => mb_substr($text, 0, 4000)]));
        app(ConsumeDirectorDeltas::class)->handle($this->stream, 0);
        $parts = $this->broadcasts->deltas('text');
        expect(count($parts))->toBeGreaterThan(1)
            ->and(implode('', array_column($parts, 'text')))->toBe(mb_substr($text, 0, 4000))
            ->and(array_column($parts, 'part'))->toBe(range(0, count($parts) - 1))
            ->and(array_unique(array_column($parts, 'seq')))->toBe([1]);
        foreach ($parts as $part) {
            expect(DirectorDeltas::publishBodyBytes($part))->toBeLessThanOrEqual(DirectorDeltas::MAX_PUBLISH_BODY_BYTES);
        }
    });

    it('L10: applies seq strictly in order, holds an out-of-order entry and dead-letters a gap that never fills', function () use ($add, $delta): void {
        // Same batch, written out of order: sorted and both applied.
        $add($delta($this->turnId, 2, 'text', ['text' => 'B']));
        $add($delta($this->turnId, 1, 'text', ['text' => 'A']));
        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0)['applied'])->toBe(2)
            ->and(directorTurnRow($this->owner, $this->turnId)->reply_text)->toBe('AB');

        // A gap: seq 4 without 3 stays pending, then dead-letters at the delivery limit.
        $id = $add($delta($this->turnId, 4, 'text', ['text' => 'D']));
        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0))->toMatchArray(['applied' => 0, 'retry' => 1])
            ->and(directorTurnRow($this->owner, $this->turnId)->last_delta_seq)->toBe(2);
        directorRedis(['XCLAIM', $this->stream->key($this->owner->id), 'laravel', 'test-consumer', '0', $id, 'IDLE', (string) (ConsumeDirectorDeltas::STALE_MS + 1000), 'RETRYCOUNT', (string) ConsumeDirectorDeltas::MAX_DELIVERIES]);
        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0)['dead'])->toBe(1);
        $dead = directorRedis(['XRANGE', $this->stream->deadKey(), '-', '+']);
        expect($dead[0][1][array_search('reason', $dead[0][1], true) + 1])->toBe('seq gap');
    });

    it('leaves a starting turn\'s deltas pending and applies them once the turn is running', function () use ($add, $delta): void {
        $setStatus = fn (string $status) => app(DatabaseScope::class)->runAsUser($this->owner->id, fn () => DB::update('update director_turns set status = ? where id = ?', [$status, $this->turnId]));
        $reclaim = fn (string $id, int $deliveries) => directorRedis(['XCLAIM', $this->stream->key($this->owner->id), 'laravel', 'test-consumer', '0', $id, 'IDLE', (string) (ConsumeDirectorDeltas::STALE_MS + 1000), 'RETRYCOUNT', (string) $deliveries]);

        // The agent's delta overtakes Laravel's commit of `running`.
        $setStatus('starting');
        $id = $add($delta($this->turnId, 1, 'text', ['text' => 'A']));
        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0))->toMatchArray(['applied' => 0, 'dropped' => 0, 'dead' => 0, 'retry' => 1])
            ->and(directorTurnRow($this->owner, $this->turnId)->last_delta_seq)->toBe(0)
            ->and($this->broadcasts->deltas('text'))->toBe([]);

        // Once running, the pending entry is applied when it is re-read.
        $setStatus('running');
        $reclaim($id, 1);
        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0)['applied'])->toBe(1)
            ->and(directorTurnRow($this->owner, $this->turnId)->reply_text)->toBe('A');

        // A turn that never leaves `starting` dead-letters at the delivery limit.
        $setStatus('starting');
        $stuck = $add($delta($this->turnId, 2, 'text', ['text' => 'B']));
        app(ConsumeDirectorDeltas::class)->handle($this->stream, 0);
        $reclaim($stuck, ConsumeDirectorDeltas::MAX_DELIVERIES);
        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0)['dead'])->toBe(1);
        $dead = directorRedis(['XRANGE', $this->stream->deadKey(), '-', '+']);
        expect($dead[0][1][array_search('reason', $dead[0][1], true) + 1])->toBe('turn still starting');
    });

    it('L11: stores and broadcasts Laravel wording for agent errors, never the agent text', function () use ($add, $delta): void {
        $add($delta($this->turnId, 1, 'error', ['error' => ['code' => 'weird_internal', 'message' => 'stack trace with a secret']]));
        app(ConsumeDirectorDeltas::class)->handle($this->stream, 0);
        $turn = directorTurnRow($this->owner, $this->turnId);
        expect($turn->error)->toBe(['code' => 'turn_failed', 'message' => 'The Director could not answer this message.'])
            ->and(json_encode($this->broadcasts->sent))->not->toContain('secret');
    });
});

it('L3: alerts need ops:read, and a turn token never carries ops:control', function (): void {
    [$turnId, $jwt] = srTurn($this);
    $scopes = asOwner(fn () => CapabilityToken::query()->where('director_turn_id', $turnId)->sole()->scopes);
    expect($scopes)->toContain('ops:read')->not->toContain('ops:control');
    srCall('GET', '/internal/v1/alerts', $jwt)->assertOk();
    srCall('GET', '/internal/v1/alerts', tokenFor(null, [CapabilityScope::GraphRead], 'director'))->assertForbidden()->assertJsonPath('error.code', 'scope');
});

it('L4: limits run_create to 3 runs per turn (replays allowed) and throttles the write routes', function (): void {
    [, $jwt] = srTurn($this);
    foreach (['a', 'b', 'c'] as $key) {
        srCall('POST', '/internal/v1/runs', $jwt, srRunBody($this), $key)->assertCreated();
    }
    srCall('POST', '/internal/v1/runs', $jwt, srRunBody($this), 'd')->assertStatus(409)->assertJsonPath('error.code', 'turn_run_limit');
    srCall('POST', '/internal/v1/runs', $jwt, srRunBody($this), 'a')->assertCreated();
    expect(asOwner(fn () => WorkflowRun::query()->count()))->toBe(3);

    $missing = (string) Str::uuid7();
    for ($i = 0; $i < 25; $i++) {
        srCall('POST', "/internal/v1/runs/{$missing}/stop", $jwt, [], "t{$i}");
    }
    srCall('POST', "/internal/v1/runs/{$missing}/stop", $jwt, [], 'over')->assertStatus(429)->assertJsonPath('error.code', 'throttled');
});

it('L5: the database ties a turn token to its turn\'s own user', function (): void {
    [$turnId] = srTurn($this);
    $other = directorUser();
    expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::table('capability_tokens')->insert([
        'jti' => (string) Str::uuid7(), 'client_id' => null, 'role_key' => 'director', 'scopes' => '["graph:read"]', 'image_budget_usd' => 0,
        'expires_at' => now()->addHour(), 'user_id' => $other->id, 'director_turn_id' => $turnId, 'created_at' => now(),
    ]))))->toThrow(QueryException::class);
});

it('L6: every request with a turn token needs a running turn and current RBAC', function (): void {
    [$turnId, $jwt] = srTurn($this);
    app(DatabaseScope::class)->runAsUser($this->owner->id, fn () => DirectorTurn::query()->whereKey($turnId)->update(['status' => 'completed']));
    srCall('GET', '/internal/v1/roles', $jwt)->assertStatus(409)->assertJsonPath('error.code', 'turn_not_running');
    srCall('POST', '/internal/v1/knowledge/search', $jwt, ['query' => 'x'])->assertStatus(409);

    [$turn2, $jwt2] = srTurn($this, 'sr-2');
    asOwner(fn () => User::query()->whereKey($this->owner->id)->update(['role_rbac' => Role::Editor->value]));
    srCall('GET', '/internal/v1/roles', $jwt2)->assertForbidden();
});

it('L6: a failure after token issuance revokes the token and ends the turn', function (): void {
    app()->instance(DirectorAgent::class, new class implements DirectorAgent
    {
        public function startTurn(DirectorTurnStartPayload $payload, string $idempotencyKey): DirectorTurnAccepted
        {
            throw new LogicException('unexpected');
        }

        public function interruptTurn(string $userId, string $turnId, string $idempotencyKey): InterruptResult
        {
            return InterruptResult::Aborted;
        }
    });
    $turn = directorTurn($this->owner)->assertCreated()->json('data.turn');
    expect([$turn['status'], $turn['cards'][0]['code']])->toBe(['failed', 'turn_failed'])
        ->and(srRevoked($turn['id']))->toBeTrue();
});

it('L7 and L8: run_stop checks visibility first and namespaces its key per turn', function (): void {
    [$turnId, $jwt] = srTurn($this);
    srCall('POST', '/internal/v1/runs/'.Str::uuid7().'/stop', $jwt, [], 'k')->assertNotFound();
    expect(Cache::get("run-stop:{$this->owner->id}:".hash('sha256', 'k')))->toBeNull();

    $run = makeRun($this->client);
    srCall('POST', "/internal/v1/runs/{$run->id}/stop", $jwt, [], 'k')->assertOk();
    expect(Cache::get("run-stop:{$this->owner->id}:".hash('sha256', "director:{$turnId}:k")))->toBe($run->id)
        ->and(Cache::get("run-stop:{$this->owner->id}:".hash('sha256', 'k')))->toBeNull();
    // The same key in the browser is a different slot: no idempotency conflict across the two.
    test()->actingAs($this->owner)->postJson('/api/v1/runs/'.makeRun($this->client)->id.'/stop', [], ['Idempotency-Key' => 'k'])->assertOk();
});

it('L9: caps a turn at 50 cards', function (): void {
    [$turnId] = srTurn($this);
    $cards = app(DirectorCards::class);
    for ($i = 0; $i < DirectorCards::MAX_CARDS; $i++) {
        $cards->issue($this->owner->id, $turnId, 'test', 'system', DirectorCards::systemBody('turn_failed', 'card', false));
    }
    expect(fn () => $cards->issue($this->owner->id, $turnId, 'test', 'system', DirectorCards::systemBody('turn_failed', 'card', false)))
        ->toThrow(TurnRefused::class);
    expect(directorTurnRow($this->owner, $turnId)->cards)->toHaveCount(50);
});
