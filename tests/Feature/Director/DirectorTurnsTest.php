<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/director.php';

use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Director\Application\ConsumeDirectorDeltas;
use App\Modules\Director\Application\DirectorCards;
use App\Modules\Director\Domain\DirectorCardSchema;
use App\Modules\Director\Infrastructure\DirectorDeltaStream;
use App\Modules\Director\Infrastructure\DirectorSession;
use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Director\Infrastructure\InterruptDirectorAgentTurn;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\AgentService\AgentReadiness;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * p1.director (Laravel half): turns, test mode, idempotency, per-user RLS, interrupt, the private
 * channel, the delta consumer and the card schema. The agent service is FakeDirectorAgent and
 * FakeAgentService (readiness); broadcasts go to FakeDirectorBroadcaster.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->readiness = fakeAgent();
    [$this->director, $this->broadcasts] = directorFakes();
    $this->owner = directorUser();
});

it('ends a turn in labelled test mode without an Anthropic key and never invents an answer', function (): void {
    $this->readiness->readiness = AgentReadiness::TestMode;

    $res = directorTurn($this->owner)->assertCreated();
    $turn = $res->json('data.turn');
    expect($turn['status'])->toBe('test_mode')
        ->and($turn['reply_text'])->toBe('')
        ->and($turn['cards'])->toHaveCount(1)
        ->and($turn['cards'][0])->toMatchArray(['type' => 'system', 'code' => 'director_not_connected', 'test_mode' => true, 'source' => ['tool' => 'laravel']])
        ->and($turn['error']['code'])->toBe('director_not_connected')
        ->and($this->director->starts)->toBe([])
        ->and(asOwner(fn () => CapabilityToken::query()->whereNotNull('director_turn_id')->count()))->toBe(0)
        ->and(DirectorCardSchema::validate($turn['cards'][0]))->toBe([]);
    expect(array_column($this->broadcasts->sent, 'user_id'))->each->toBe($this->owner->id)
        ->and($this->broadcasts->deltas('card')[0]['card']['code'])->toBe('director_not_connected')
        ->and($this->broadcasts->deltas('status')[0]['status'])->toBe('test_mode');
});

it('ends a turn as unavailable when the agent service is unreachable', function (): void {
    $this->readiness->readiness = AgentReadiness::Unreachable;
    directorTurn($this->owner)->assertCreated()->assertJsonPath('data.turn.status', 'unavailable')->assertJsonPath('data.turn.cards.0.code', 'agent_unreachable')
        ->assertJsonPath('data.turn.cards.0.test_mode', false);
});

it('starts a live turn with a per-turn token, stores the session id only in director_sessions, and resumes it', function (): void {
    $res = directorTurn($this->owner)->assertCreated();
    $turnId = $res->json('data.turn.id');
    $start = $this->director->starts[0];
    $session = app(DatabaseScope::class)->runAsUser($this->owner->id, fn () => DirectorSession::query()->where('user_id', $this->owner->id)->sole());

    expect($res->json('data.turn.status'))->toBe('running')
        ->and($start['key'])->toBe("director:{$turnId}:start")
        ->and([$start['payload']->sessionId, $start['payload']->model, $start['payload']->maxTurns, $start['payload']->maxBudgetUsd, $start['payload']->deadlineSeconds])->toBe([null, 'claude-opus-5-5', 12, 1.5, 600])
        ->and($start['payload']->streamKey)->toBe("orbit:director:{$this->owner->id}")
        ->and([$session->status, $session->session_id])->toBe(['active', 'director-session-'.substr(hash('sha256', $this->owner->id), 0, 12)])
        ->and($res->getContent())->not->toContain((string) $session->session_id)
        ->and(asOwner(fn () => Event::query()->get()->contains(fn (Event $e) => str_contains((string) json_encode($e->payload), (string) $session->session_id))))->toBeFalse();
    $token = asOwner(fn () => CapabilityToken::query()->where('director_turn_id', $turnId)->sole());
    expect([$token->role_key, $token->client_id, $token->user_id, $token->scopes])
        ->toBe(['director', null, $this->owner->id, ['context:read', 'graph:read', 'knowledge:read', 'artifact:read', 'run:create', 'run:stop', 'approval:request', 'ops:read']]);

    // The next turn resumes the stored session.
    app(DatabaseScope::class)->runAsUser($this->owner->id, fn () => DirectorTurn::query()->whereKey($turnId)->update(['status' => 'completed']));
    directorTurn($this->owner, 'And the approvals?', 'turn-2')->assertCreated();
    expect($this->director->starts[1]['payload']->sessionId)->toBe($session->session_id);
});

it('is idempotent per user and key, and refuses a second open turn', function (): void {
    $first = directorTurn($this->owner)->assertCreated()->json('data.turn');
    expect(directorTurn($this->owner)->assertOk()->json('data.turn'))->toBe($first)
        ->and($this->director->starts)->toHaveCount(1);
    directorTurn($this->owner, 'Something else')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    directorTurn($this->owner, 'Another question', 'turn-2')->assertStatus(409)->assertJsonPath('error.code', 'turn_in_progress')->assertJsonPath('error.turn_id', $first['id']);

    // The same key from another user is that user's own turn.
    $other = directorUser();
    expect(directorTurn($other)->assertCreated()->json('data.turn.id'))->not->toBe($first['id']);
    test()->actingAs($this->owner)->postJson('/api/v1/director/turns', ['text' => 'x'])->assertStatus(422);
});

it('closes an open turn past its deadline before starting the next', function (): void {
    $first = directorTurn($this->owner)->assertCreated()->json('data.turn.id');
    $this->travel(700)->seconds();
    directorTurn($this->owner, 'Next', 'turn-2')->assertCreated();

    $stale = directorTurnRow($this->owner, $first);
    expect([$stale->status, $stale->error['code']])->toBe(['failed', 'deadline_passed'])
        ->and(asOwner(fn () => CapabilityToken::query()->where('director_turn_id', $first)->sole()->revoked_at))->not->toBeNull();
    Queue::assertPushed(InterruptDirectorAgentTurn::class, fn (InterruptDirectorAgentTurn $job) => $job->turnId === $first);
});

it('fails a turn the agent service does not take, with a system card', function (string $mode, string $code): void {
    $this->director->onStart = $mode;
    $turn = directorTurn($this->owner)->assertCreated()->json('data.turn');
    expect([$turn['status'], $turn['cards'][0]['code']])->toBe([$mode === 'test_mode' ? 'test_mode' : 'failed', $code])
        ->and(asOwner(fn () => CapabilityToken::query()->where('director_turn_id', $turn['id'])->sole()->revoked_at))->not->toBeNull();
})->with([
    'test mode' => ['test_mode', 'director_not_connected'],
    'busy' => ['busy', 'agent_busy'],
    'rejected' => ['rejected', 'turn_failed'],
    'no answer' => ['unavailable', 'turn_failed'],
]);

it('validates the turn body and attachments', function (): void {
    directorTurn($this->owner, '   ')->assertStatus(422);
    directorTurn($this->owner, str_repeat('a', 4001))->assertStatus(422);
    $tooMany = array_fill(0, 6, ['type' => 'client', 'id' => (string) Str::uuid7()]);
    directorTurn($this->owner, 'x', 'k1', $tooMany)->assertStatus(422);
    directorTurn($this->owner, 'x', 'k2', [['type' => 'client', 'id' => (string) Str::uuid7()]])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['attachments.0.id']]]);
    directorTurn($this->owner, 'x', 'k3', [['type' => 'secret', 'id' => (string) Str::uuid7()]])->assertStatus(422);
    $client = makeClient('Attached');
    directorTurn($this->owner, 'Look at this client', 'k4', [['type' => 'client', 'id' => $client->id]])->assertCreated()
        ->assertJson(['data' => ['turn' => ['attachments' => [['type' => 'client', 'id' => $client->id]]]]]);
});

it('lets only view-office holders use the Director', function (Role $role, int $status): void {
    directorTurn(directorUser($role))->assertStatus($status);
})->with(['owner' => [Role::Owner, 201], 'producer' => [Role::Producer, 201], 'editor' => [Role::Editor, 403], 'client viewer' => [Role::ClientViewer, 403]]);

it('isolates Director sessions and turns per user with row-level security', function (): void {
    $mine = directorTurn($this->owner)->assertCreated()->json('data.turn.id');
    $other = directorUser();
    directorTurn($other, 'Mine', 'other-1')->assertCreated();

    $scope = app(DatabaseScope::class);
    expect($scope->runAsUser($other->id, fn () => [DirectorTurn::query()->count(), DirectorTurn::query()->find($mine), DirectorSession::query()->count()]))->toBe([1, null, 1])
        // Even the owner scope sees nothing without the user setting.
        ->and(asOwner(fn () => [DB::table('director_turns')->count(), DB::table('director_sessions')->count()]))->toBe([0, 0])
        ->and($scope->runAsUser($other->id, fn () => DB::table('director_turns')->where('id', $mine)->update(['text' => 'tampered'])))->toBe(0);
    expect(fn () => $scope->runAsUser($other->id, fn () => DB::transaction(fn () => DB::table('director_sessions')->insert(['id' => (string) Str::uuid7(), 'user_id' => $this->owner->id, 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]))))
        ->toThrow(QueryException::class);

    $list = test()->actingAs($other)->getJson('/api/v1/director/turns')->assertOk()->json('data.turns');
    expect(array_column($list, 'text'))->toBe(['Mine']);
    test()->actingAs($other)->postJson('/api/v1/director/interrupt', ['turn_id' => $mine], ['Idempotency-Key' => 'i'])->assertNotFound();
});

it('interrupts the open turn, revokes its token and tells the agent service after commit', function (): void {
    $turnId = directorTurn($this->owner)->assertCreated()->json('data.turn.id');
    test()->actingAs($this->owner)->postJson('/api/v1/director/interrupt', [], ['Idempotency-Key' => 'int-1'])
        ->assertOk()->assertJsonPath('data', ['turn_id' => $turnId, 'status' => 'interrupted', 'changed' => true]);

    expect(directorTurnRow($this->owner, $turnId)->status)->toBe('interrupted')
        ->and(asOwner(fn () => CapabilityToken::query()->where('director_turn_id', $turnId)->sole()->revoked_at))->not->toBeNull()
        ->and($this->broadcasts->deltas('status'))->toContain(['turn_id' => $turnId, 'seq' => null, 'type' => 'status', 'status' => 'interrupted', 'error' => ['code' => 'interrupted', 'message' => 'Interrupted by the user.']]);
    Queue::assertPushed(InterruptDirectorAgentTurn::class, fn (InterruptDirectorAgentTurn $job) => $job->turnId === $turnId && $job->userId === $this->owner->id);
    (new InterruptDirectorAgentTurn($this->owner->id, $turnId))->handle($this->director);
    expect($this->director->interrupts[0]['key'])->toBe("director:{$turnId}:interrupt");

    test()->actingAs($this->owner)->postJson('/api/v1/director/interrupt', [], ['Idempotency-Key' => 'int-2'])->assertOk()->assertJsonPath('data.changed', false);
    test()->actingAs($this->owner)->postJson('/api/v1/director/interrupt', [])->assertStatus(422);
});

it('authorizes the private director channel for its own user only', function (): void {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => '1']);
    Broadcast::purge();
    require base_path('routes/channels.php');
    $other = directorUser();
    $editor = directorUser(Role::Editor);
    $auth = fn ($user, string $id) => test()->actingAs($user)->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-director.{$id}"]);

    $auth($this->owner, $this->owner->id)->assertOk();
    $auth($this->owner, $other->id)->assertForbidden();
    $auth($other, $this->owner->id)->assertForbidden();
    $auth($editor, $editor->id)->assertForbidden();
});

describe('delta consumer', function (): void {
    beforeEach(function (): void {
        config(['orbit.director.stream_prefix' => 'orbit:test:director:'.bin2hex(random_bytes(4)).':']);
        $this->stream = DirectorDeltaStream::fromConfig('test-consumer');
        $this->turnId = directorTurn($this->owner)->assertCreated()->json('data.turn.id');
        $this->broadcasts->sent = [];
    });

    afterEach(function (): void {
        foreach ([$this->stream->key($this->owner->id), $this->stream->deadKey()] as $key) {
            directorRedis(['DEL', $key]);
        }
    });

    $add = function (string $userId, array $delta): void {
        directorRedis(['XADD', test()->stream->key($userId), '*', 'delta', json_encode($delta)]);
    };

    it('completes real output with unknown accounting without a zero cost row', function () use ($add): void {
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 1, 'type' => 'text', 'text' => 'Completed reply.']);
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 2, 'type' => 'done', 'spend_known' => false]);
        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0)['applied'])->toBe(2);
        $turn = directorTurnRow($this->owner, $this->turnId);
        expect($turn->status)->toBe('completed')
            ->and($turn->accounting_status)->toBe('unknown')
            ->and($turn->reply_text)->toBe('Completed reply.')
            ->and($turn->result)->toBeNull()
            ->and(asOwner(fn () => CostLedgerEntry::query()->where('idempotency_key', "director:{$this->turnId}")->exists()))->toBeFalse();
    });

    it('broadcasts text, stored cards and the end of the turn, and records the cost estimate', function () use ($add): void {
        $card = app(DirectorCards::class)->issue($this->owner->id, $this->turnId, 'graph_read_roles', 'system', DirectorCards::systemBody('turn_failed', 'stand-in card', false));
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 1, 'type' => 'text', 'text' => 'Two roles are working. ']);
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 2, 'type' => 'card', 'card_id' => $card['card_id']]);
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 2, 'type' => 'text', 'text' => 'repeat']);
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 3, 'type' => 'done', 'result' => ['num_turns' => 3, 'total_cost_usd_estimate' => 0.4213, 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn']]);

        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0))->toBe(['applied' => 3, 'dropped' => 1, 'dead' => 0, 'retry' => 0]);
        $turn = directorTurnRow($this->owner, $this->turnId);
        expect([$turn->status, $turn->reply_text, $turn->last_delta_seq, $turn->result['estimate']])->toBe(['completed', 'Two roles are working. ', 3, true])
            ->and($this->broadcasts->deltas('text'))->toBe([['turn_id' => $this->turnId, 'seq' => 1, 'type' => 'text', 'part' => 0, 'text' => 'Two roles are working. ']])
            ->and($this->broadcasts->deltas('card')[0]['card'])->toEqual($card)
            ->and(end($this->broadcasts->sent)['delta']['status'])->toBe('completed')
            ->and(asOwner(fn () => CapabilityToken::query()->where('director_turn_id', $this->turnId)->sole()->revoked_at))->not->toBeNull();
        $cost = asOwner(fn () => CostLedgerEntry::query()->where('idempotency_key', "director:{$this->turnId}")->sole());
        expect([$cost->operation, $cost->client_id, $cost->run_id, (string) $cost->usd_estimate])->toBe(['director_turn', null, null, '0.421300']);

        // A late delta for the ended turn is dropped.
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 9, 'type' => 'text', 'text' => 'late']);
        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0)['dropped'])->toBe(1);
    });

    it('trusts nothing in an entry: unknown cards, other users\' turns and malformed entries are dead-lettered', function () use ($add): void {
        $other = directorUser();
        $otherTurn = directorTurn($other, 'Theirs', 'other-turn')->assertCreated()->json('data.turn.id');
        $this->broadcasts->sent = [];
        // A card id the agent invented.
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 1, 'type' => 'card', 'card_id' => (string) Str::uuid7()]);
        // Another user's turn on this user's stream.
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $otherTurn, 'seq' => 1, 'type' => 'text', 'text' => 'cross-user']);
        // Malformed: a card body instead of a reference, an extra key, a bad seq.
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 2, 'type' => 'card', 'card_id' => (string) Str::uuid7(), 'card' => ['type' => 'status']]);
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 0, 'type' => 'text', 'text' => 'x']);
        directorRedis(['XADD', $this->stream->key($this->owner->id), '*', 'delta', 'not json']);

        expect(app(ConsumeDirectorDeltas::class)->handle($this->stream, 0))->toBe(['applied' => 0, 'dropped' => 0, 'dead' => 5, 'retry' => 0])
            ->and($this->broadcasts->sent)->toBe([])
            ->and(directorTurnRow($other, $otherTurn)->reply_text)->toBe('');
        $reasons = array_map(fn ($e) => $e[1][array_search('reason', $e[1], true) + 1], directorRedis(['XRANGE', $this->stream->deadKey(), '-', '+']));
        expect($reasons)->toContain('unknown card', 'turn not found');
        directorRedis(['DEL', $this->stream->key($other->id)]);
    });

    it('marks a turn failed on an error delta', function () use ($add): void {
        $add($this->owner->id, ['id' => (string) Str::uuid7(), 'turn_id' => $this->turnId, 'seq' => 1, 'type' => 'error', 'error' => ['code' => 'max_budget', 'message' => 'Turn budget reached.']]);
        app(ConsumeDirectorDeltas::class)->handle($this->stream, 0);
        $turn = directorTurnRow($this->owner, $this->turnId);
        expect([$turn->status, $turn->error])->toBe(['failed', ['code' => 'max_budget', 'message' => 'The Director reached its budget for this message before finishing.']]);
    });
});

describe('card schema', function (): void {
    $base = fn (string $type): array => ['card_id' => (string) Str::uuid7(), 'type' => $type, 'turn_id' => (string) Str::uuid7(), 'created_at' => '2026-11-02T10:00:00.000000Z', 'source' => ['tool' => 'graph_read_roles']];

    it('accepts every card type built from rows', function () use ($base): void {
        $id = (string) Str::uuid7();
        $cards = [
            $base('status') + ['roles' => [['key' => 'strategist', 'name' => 'Strategist', 'department' => 'Research & Strategy', 'state' => 'working', 'active_steps' => 1]], 'runs_active' => 1, 'approvals_waiting' => 0, 'ai_paused' => false, 'last_seq' => 12],
            $base('run') + ['action' => 'created', 'run' => ['id' => $id, 'client_id' => null, 'client_name' => null, 'definition_key' => 'occasion_brief', 'status' => 'queued', 'outcome' => null, 'created_at' => null, 'steps' => [['id' => $id, 'key' => 'discover', 'role_key' => 'researcher', 'status' => 'queued', 'attempt' => 1, 'awaiting_approval_kind' => null]]]],
            $base('approval') + ['approval' => ['id' => $id, 'kind' => 'brief', 'status' => 'pending', 'run_id' => $id, 'step_id' => $id, 'step_key' => 'assess', 'role_key' => 'strategist', 'client_id' => $id, 'client_name' => 'Hawler Bakery', 'round' => 0, 'summary' => null, 'created_at' => '2026-11-02T10:00:00.000000Z'], 'actions' => ['approve', 'reject', 'revise'], 'reason_codes' => ['other'], 'concepts' => null, 'design' => null],
            $base('approval') + ['approval' => ['id' => $id, 'kind' => 'concept', 'status' => 'pending', 'run_id' => $id, 'step_id' => $id, 'step_key' => 'finalize', 'role_key' => 'creative_director', 'client_id' => $id, 'client_name' => 'Hawler Bakery', 'round' => 0, 'summary' => null, 'created_at' => null], 'actions' => ['approve'], 'reason_codes' => ['other'],
                'concepts' => ['artifact_id' => $id, 'version' => 2, 'items' => [['id' => 'c1', 'title' => 'Coffee ritual', 'hook' => null, 'similarity' => 0.42, 'flagged' => false], ['id' => 'c2', 'title' => 'Tea', 'hook' => 'Sip', 'similarity' => null, 'flagged' => false]], 'originality' => ['status' => 'scored', 'reason' => null, 'window_days' => 180, 'compared_against' => 6]], 'design' => null],
            $base('approval') + ['approval' => ['id' => $id, 'kind' => 'graphic', 'status' => 'pending', 'run_id' => $id, 'step_id' => $id, 'step_key' => 'finalize', 'role_key' => 'designer', 'client_id' => $id, 'client_name' => 'Hawler Bakery', 'round' => 0, 'summary' => null, 'created_at' => '2026-11-02T10:00:00.000000Z'], 'actions' => ['approve'], 'reason_codes' => ['other'], 'concepts' => null,
                'design' => ['artifact_id' => $id, 'kind' => 'carousel', 'version' => 1, 'title' => 'Lunch', 'caption' => null, 'slides' => [['artifact_id' => $id, 'title' => 'Slide', 'version' => 1, 'template_key' => 'feed_post_v1', 'locales' => ['ckb', 'en'], 'qa' => ['status' => 'fail', 'failed' => ['logo']], 'sizes' => [['locale' => 'ckb', 'size' => '1080x1350', 'asset_id' => $id, 'width_px' => 1080, 'height_px' => 1350]]]]]],
            $base('sources') + ['refs' => [['kind' => 'client_profile', 'ref' => $id, 'label' => 'Hawler Bakery', 'fetched_at' => null]], 'stub' => true, 'note' => 'stub'],
            $base('alerts') + ['alerts' => [['kind' => 'blocker', 'id' => $id, 'reason_code' => 'budget', 'run_id' => $id, 'step_id' => $id, 'role_key' => 'researcher', 'client_id' => null, 'summary' => 'Step discover blocked (budget)', 'created_at' => null]], 'note' => null],
            $base('system') + DirectorCards::systemBody('director_not_connected', 'Not connected.', true),
        ];
        foreach ($cards as $card) {
            expect(DirectorCardSchema::validate($card))->toBe([], $card['type']);
        }
    });

    it('refuses cards that do not match', function (array $card): void {
        expect(DirectorCardSchema::validate($card))->not->toBe([])
            ->and(fn () => DirectorCardSchema::assertValid($card))->toThrow(InvalidArgumentException::class);
    })->with([
        'unknown type' => [['type' => 'free_text', 'text' => 'hi']],
        'extra key' => [fn () => $base('system') + DirectorCards::systemBody('turn_failed', 'x', false) + ['answer' => 'invented']],
        'bad role state' => [fn () => $base('status') + ['roles' => [['key' => 'strategist', 'name' => 'S', 'department' => 'D', 'state' => 'thinking', 'active_steps' => 1]], 'runs_active' => 0, 'approvals_waiting' => 0, 'ai_paused' => false, 'last_seq' => 0]],
        'unknown system code' => [fn () => $base('system') + ['code' => 'all_good', 'message' => 'x', 'test_mode' => false]],
        'missing field' => [fn () => $base('sources') + ['refs' => []]],
        'bad action' => [fn () => $base('approval') + ['approval' => [], 'actions' => ['publish'], 'reason_codes' => []]],
    ]);
});
