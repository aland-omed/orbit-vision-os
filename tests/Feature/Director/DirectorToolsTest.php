<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/director.php';

use App\Modules\Approvals\Application\OpenApproval;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Director\Application\ConsumeDirectorDeltas;
use App\Modules\Director\Domain\DirectorCardSchema;
use App\Modules\Director\Infrastructure\DirectorDeltaStream;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\RoleScopes;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * p1.director tools on /internal/v1 (ADR 0013): each tool's scope, the bound user's RBAC re-checked
 * for writes, run_create creating a real W2 run as the user via director, cards built from rows
 * and stored on the turn.
 */

beforeEach(function (): void {
    Queue::fake();
    fakeAgent();
    [$this->director, $this->broadcasts] = directorFakes();
    app(LoadWorkflowDefinitions::class)->handle();
    $this->owner = directorUser();
    $this->client = makeClient('Hawler Bakery');
});

/** @return array{0: string, 1: string} turn id and the turn's capability JWT */
function dkTurn(object $t, User $user, string $key = 'tool-turn'): array
{
    $turnId = directorTurn($user, 'Start an occasion brief for Hawler Bakery', $key)->assertCreated()->json('data.turn.id');

    return [$turnId, directorJwt($t->director, $turnId)];
}

function dkCall(string $method, string $uri, string $jwt, array $body = [], ?string $key = null): TestResponse
{
    $headers = ['Authorization' => "Bearer {$jwt}"] + ($key === null ? [] : ['Idempotency-Key' => $key]);

    return test()->flushHeaders()->json($method, $uri, $body, $headers);
}

function dkRunBody(object $t, array $override = []): array
{
    return $override + ['definition_key' => 'occasion_brief', 'client_id' => $t->client->id, 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31'], 'note' => 'Newroz focus'];
}

it('issues a write-capable all-clients token only bound to a user and a turn', function (): void {
    expect(fn () => app(IssueCapabilityToken::class)->handle(null, 'director', [CapabilityScope::GraphRead, CapabilityScope::RunCreate]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(IssueCapabilityToken::class)->handle(null, 'researcher', [CapabilityScope::GraphRead]))->toThrow(InvalidArgumentException::class)
        ->and(RoleScopes::directorTurnScopes())->not->toContain(CapabilityScope::ApprovalRecord)
        ->and(RoleScopes::allClientsScopesValid('director', [CapabilityScope::RunCreate], turnBound: false))->toBeFalse()
        ->and(RoleScopes::allClientsScopesValid('director', [CapabilityScope::RunCreate], turnBound: true))->toBeTrue();
    // The database refuses a binding on anything but a client-less director token.
    expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::table('capability_tokens')->insert([
        'jti' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'role_key' => 'director', 'scopes' => '["graph:read"]', 'image_budget_usd' => 0,
        'expires_at' => now()->addHour(), 'user_id' => $this->owner->id, 'director_turn_id' => null, 'created_at' => now(),
    ]))))->toThrow(QueryException::class);
});

it('serves graph_read_roles with a status card stored on the turn, and no card to other tokens', function (): void {
    [$turnId, $jwt] = dkTurn($this, $this->owner);
    $res = dkCall('GET', '/internal/v1/roles', $jwt)->assertOk();
    $card = $res->json('data.card');
    expect($card['type'])->toBe('status')
        ->and(DirectorCardSchema::validate($card))->toBe([])
        ->and(collect($card['roles'])->pluck('key'))->toContain('director', 'strategist')
        ->and(directorTurnRow($this->owner, $turnId)->cards[0]['card_id'])->toBe($card['card_id']);

    $readOnly = tokenFor(null, [CapabilityScope::GraphRead], 'director');
    expect(dkCall('GET', '/internal/v1/roles', $readOnly)->assertOk()->json('data'))->not->toHaveKey('card');
});

it('creates a real W2 run as the user via director, idempotently', function (): void {
    [$turnId, $jwt] = dkTurn($this, $this->owner);
    $res = dkCall('POST', '/internal/v1/runs', $jwt, dkRunBody($this), 'brief-1')->assertCreated();
    $run = asOwner(fn () => WorkflowRun::query()->findOrFail($res->json('data.run_id')));
    $steps = asOwner(fn () => RunStep::query()->where('run_id', $run->id)->orderBy('created_at')->orderBy('id')->get());

    expect([$run->definition_key, $run->client_id, $run->created_by, $run->status])->toBe(['occasion_brief', $this->client->id, $this->owner->id, 'queued'])
        ->and($run->trigger)->toEqual(['kind' => 'director', 'by' => "user:{$this->owner->id}", 'via' => 'director', 'turn_id' => $turnId, 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31'], 'note' => 'Newroz focus'])
        ->and($steps->map(fn ($s) => [$s->key, $s->status])->all())->toBe([['discover', 'queued'], ['assess', 'pending']])
        ->and(asOwner(fn () => Event::query()->where('run_id', $run->id)->where('type', 'run.created')->sole()->actor))->toBe("user:{$this->owner->id}");
    $card = $res->json('data.card');
    expect([$card['type'], $card['action'], $card['run']['id'], $card['run']['client_name']])->toBe(['run', 'created', $run->id, 'Hawler Bakery'])
        ->and(DirectorCardSchema::validate($card))->toBe([]);

    // Replay: same run. Different body under the same key: conflict.
    expect(dkCall('POST', '/internal/v1/runs', $jwt, dkRunBody($this), 'brief-1')->assertCreated()->json('data.run_id'))->toBe($run->id)
        ->and(asOwner(fn () => WorkflowRun::query()->count()))->toBe(1);
    dkCall('POST', '/internal/v1/runs', $jwt, dkRunBody($this, ['note' => 'other']), 'brief-1')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
});

it('validates run_create input and allows only the configured definitions', function (array $override, int $status): void {
    [, $jwt] = dkTurn($this, $this->owner);
    dkCall('POST', '/internal/v1/runs', $jwt, dkRunBody($this, $override), 'v')->assertStatus($status);
})->with([
    'definition not allowed' => [['definition_key' => 'ask_strategist'], 422],
    'window reversed' => [['window' => ['from' => '2027-05-01', 'to' => '2027-03-01']], 422],
    'window too long' => [['window' => ['from' => '2027-01-01', 'to' => '2028-06-01']], 422],
    'unknown client' => [['client_id' => '01a19cc6-0000-7000-8000-000000000000'], 404],
]);

it('re-checks the bound user\'s RBAC on write tools, never the token', function (): void {
    $producer = directorUser(Role::Producer);
    [, $jwt] = dkTurn($this, $producer, 'producer-turn');
    dkCall('POST', '/internal/v1/runs', $jwt, dkRunBody($this), 'p-1')->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    $run = makeRun($this->client);
    dkCall('POST', "/internal/v1/runs/{$run->id}/stop", $jwt, [], 'p-2')->assertForbidden();
    // Reads and alerts are allowed for a view-office holder.
    dkCall('GET', '/internal/v1/roles', $jwt)->assertOk();
    dkCall('GET', '/internal/v1/alerts', $jwt)->assertOk();
    expect(asOwner(fn () => WorkflowRun::query()->count()))->toBe(1);
});

it('refuses write tools to tokens without the scope or without a turn', function (): void {
    $readOnly = tokenFor(null, [CapabilityScope::GraphRead], 'director');
    dkCall('POST', '/internal/v1/runs', $readOnly, dkRunBody($this), 'x')->assertForbidden()->assertJsonPath('error.code', 'scope');
    $step = tokenFor($this->client, [CapabilityScope::GraphRead, CapabilityScope::ApprovalRequest], 'designer');
    dkCall('POST', '/internal/v1/approvals/request', $step, ['approval_id' => (string) Str::uuid7()])->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    dkCall('GET', '/internal/v1/alerts', $readOnly)->assertForbidden()->assertJsonPath('error.code', 'scope');

    // A turn that ended revokes its token: every tool answers 401.
    [, $jwt] = dkTurn($this, $this->owner);
    test()->actingAs($this->owner)->postJson('/api/v1/director/interrupt', [], ['Idempotency-Key' => 'end']);
    dkCall('POST', '/internal/v1/runs', $jwt, dkRunBody($this), 'late')->assertUnauthorized()->assertJsonPath('error.code', 'invalid_token');
    dkCall('GET', '/internal/v1/roles', $jwt)->assertUnauthorized();
});

it('stops a run as the user via director', function (): void {
    [$turnId, $jwt] = dkTurn($this, $this->owner);
    $runId = dkCall('POST', '/internal/v1/runs', $jwt, dkRunBody($this), 'create')->json('data.run_id');
    $res = dkCall('POST', "/internal/v1/runs/{$runId}/stop", $jwt, [], 'stop-1')->assertOk();
    expect($res->json('data'))->toMatchArray(['run_id' => $runId, 'status' => 'cancelled', 'changed' => true])
        ->and($res->json('data.card.action'))->toBe('stopped')
        ->and($res->json('data.card.run.status'))->toBe('cancelled');
    $event = asOwner(fn () => Event::query()->where('run_id', $runId)->where('type', 'run.cancelled')->sole());
    expect([$event->actor, $event->payload['via'], $event->payload['turn_id'], $event->payload['reason']])->toBe(["user:{$this->owner->id}", 'director', $turnId, 'stopped by the owner via the Director']);
    dkCall('POST', "/internal/v1/runs/{$runId}/stop", $jwt, [])->assertStatus(422);
});

it('surfaces a pending approval as a card and never decides it', function (): void {
    $run = makeRun($this->client);
    $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'assess', 'role_key' => 'strategist', 'status' => 'completed', 'awaiting_approval_kind' => 'brief', 'output' => ['summary_for_next_role' => 'Newroz carousel.']]));
    $approval = asOwner(fn () => app(OpenApproval::class)->handle($step, 'brief')[0]);

    [, $jwt] = dkTurn($this, $this->owner);
    $card = dkCall('POST', '/internal/v1/approvals/request', $jwt, ['approval_id' => $approval->id])->assertOk()->json('data.card');
    expect([$card['type'], $card['approval']['id'], $card['approval']['summary'], $card['actions']])->toBe(['approval', $approval->id, 'Newroz carousel.', ['approve', 'reject', 'revise']])
        ->and(DirectorCardSchema::validate($card))->toBe([])
        ->and(asOwner(fn () => Approval::query()->findOrFail($approval->id)->status))->toBe('pending');

    // A producer may see it but not decide it: no actions on the card.
    [, $producerJwt] = dkTurn($this, directorUser(Role::Producer), 'p-turn');
    expect(dkCall('POST', '/internal/v1/approvals/request', $producerJwt, ['approval_id' => $approval->id])->assertOk()->json('data.card.actions'))->toBe([]);
    dkCall('POST', '/internal/v1/approvals/request', $jwt, ['approval_id' => (string) Str::uuid7()])->assertNotFound();
});

it('lists open blockers as alerts with an alerts card', function (): void {
    $run = makeRun($this->client);
    $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'discover', 'role_key' => 'researcher', 'status' => 'blocked']));
    asOwner(fn () => Blocker::query()->create(['step_id' => $step->id, 'run_id' => $run->id, 'client_id' => $this->client->id, 'reason_code' => 'budget', 'detail' => []]));
    [, $jwt] = dkTurn($this, $this->owner);

    $data = dkCall('GET', '/internal/v1/alerts', $jwt)->assertOk()->json('data');
    expect([$data['source'], $data['alerts'][0]['reason_code'], $data['alerts'][0]['role_key'], $data['card']['type']])->toBe(['blockers', 'budget', 'researcher', 'alerts'])
        ->and(DirectorCardSchema::validate($data['card']))->toBe([]);
});

it('answers knowledge_search as a labelled stub over client profiles, within the token\'s client', function (): void {
    [, $jwt] = dkTurn($this, $this->owner);
    makeClient('Duhok Sweets');
    $data = dkCall('POST', '/internal/v1/knowledge/search', $jwt, ['query' => 'hawler'])->assertOk()->json('data');
    expect([$data['stub'], $data['source'], count($data['hits']), $data['hits'][0]['kind'], $data['hits'][0]['score']])->toBe([true, 'clients+occasions+facts', 1, 'client_profile', null])
        ->and($data['card']['stub'])->toBeTrue()
        ->and($data['card']['refs'][0]['label'])->toBe('Hawler Bakery');

    // A client token sees its own client only and cannot filter for another.
    $other = makeClient('Hawler Other');
    $clientToken = tokenFor($this->client, [CapabilityScope::KnowledgeRead]);
    expect(dkCall('POST', '/internal/v1/knowledge/search', $clientToken, ['query' => 'hawler'])->assertOk()->json('data.hits'))->toHaveCount(1);
    dkCall('POST', '/internal/v1/knowledge/search', $clientToken, ['query' => 'x', 'filters' => ['client_id' => $other->id]])->assertForbidden()->assertJsonPath('error.code', 'client_isolation');
    dkCall('POST', '/internal/v1/knowledge/search', $clientToken, ['query' => ''])->assertStatus(422);
});

it('reads steps and approvals for graph_read, and a run card on a run read', function (): void {
    [, $jwt] = dkTurn($this, $this->owner);
    $runId = dkCall('POST', '/internal/v1/runs', $jwt, dkRunBody($this), 'c')->json('data.run_id');
    expect(collect(dkCall('GET', "/internal/v1/steps?run_id={$runId}", $jwt)->assertOk()->json('data'))->pluck('key')->all())->toBe(['discover', 'assess'])
        ->and(dkCall('GET', "/internal/v1/runs/{$runId}", $jwt)->assertOk()->json('data.card.action'))->toBe('read')
        ->and(dkCall('GET', '/internal/v1/approvals?status=pending', $jwt)->assertOk()->json('data'))->toBe([]);
    dkCall('GET', '/internal/v1/steps', $jwt)->assertStatus(422);
    // A client token cannot read another client's run.
    $other = tokenFor(makeClient('Other'), [CapabilityScope::GraphRead]);
    dkCall('GET', "/internal/v1/steps?run_id={$runId}", $other)->assertNotFound();
});

it('broadcasts a tool\'s card when the agent references it on the stream', function (): void {
    config(['orbit.director.stream_prefix' => 'orbit:test:director:'.bin2hex(random_bytes(4)).':']);
    [$turnId, $jwt] = dkTurn($this, $this->owner);
    $card = dkCall('GET', '/internal/v1/roles', $jwt)->json('data.card');
    $stream = DirectorDeltaStream::fromConfig('test');
    directorRedis(['XADD', $stream->key($this->owner->id), '*', 'delta', json_encode(['id' => (string) Str::uuid7(), 'turn_id' => $turnId, 'seq' => 1, 'type' => 'card', 'card_id' => $card['card_id']])]);
    $this->broadcasts->sent = [];

    app(ConsumeDirectorDeltas::class)->handle($stream, 0);
    expect($this->broadcasts->deltas('card')[0]['card'])->toEqual($card);
    directorRedis(['DEL', $stream->key($this->owner->id)]);
    expect(app(DatabaseScope::class)->runAsUser($this->owner->id, fn () => DB::table('director_turns')->count()))->toBe(1);
});
