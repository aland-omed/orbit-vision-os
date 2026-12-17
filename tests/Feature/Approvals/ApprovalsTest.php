<?php

declare(strict_types=1);

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Clients\Infrastructure\ClientMember;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Application\UserDatabaseScope;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\CancelRun;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\ContextPack;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * p1.approval: the pending row at a gated completion, and POST /api/v1/approvals (approve, reject,
 * revise once, revise twice), idempotency, RLS, permissions, the counter, the snapshot and the
 * panel's approval_id. W2 runs through the dispatcher with a FakeAgentService.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    app(LoadWorkflowDefinitions::class)->handle();
    $this->client = makeClient('Hawler Bakery');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
});

/** @return array<string, mixed> */
function apOutput(string $summary, array $output): array
{
    return ['summary_for_next_role' => $summary, 'output' => $output, 'evidence' => [], 'confidence' => 'medium', 'open_questions' => [], 'requests' => []];
}

/** @return array<string, mixed> */
function apDiscover(): array
{
    return apOutput('Newroz is the strongest fit.', ['window' => ['from' => '2027-03-01', 'to' => '2027-05-31'], 'occasions' => [[
        'name' => 'Newroz', 'occasion_id' => null, 'date' => '2027-03-21', 'tier' => 'krg', 'status' => 'approved', 'requires_announcement' => false,
        'relevance' => 'Biggest seasonal moment.', 'sources' => [['url' => 'https://gov.krd/english/news/newroz', 'fetched_at' => '2027-02-01T10:00:00Z', 'source_id' => null]],
    ]], 'memo_artifact_id' => null, 'coverage' => ['registry' => 'empty', 'web_search' => 'not_configured', 'web_fetch' => 'used']]);
}

/** @return array<string, mixed> */
function apAssess(string $angle = 'Kulicha for the family table'): array
{
    return apOutput("Recommend {$angle}.", ['recommendations' => [[
        'occasion' => 'Newroz', 'date' => '2027-03-21', 'angle' => $angle, 'rationale' => 'Approved date.', 'formats' => ['carousel'], 'lead_time_days' => 14, 'risks' => [], 'occasion_id' => null, 'source_ids' => [],
    ]], 'not_recommended' => [], 'strategy_artifact_id' => null]);
}

function apStep(WorkflowRun $run, string $key): RunStep
{
    return asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', $key)->orderByDesc('attempt')->firstOrFail());
}

function apRun(WorkflowRun $run): WorkflowRun
{
    return asOwner(fn () => WorkflowRun::query()->findOrFail($run->id));
}

/** Starts the step through the dispatcher and completes it with the fake agent's token and session. */
function apFinish(object $t, WorkflowRun $run, string $key, array $output): RunStep
{
    app(StartReadySteps::class)->handle();
    $step = apStep($run, $key);
    expect($step->status)->toBe('running');
    test()->flushHeaders()->postJson("/internal/v1/steps/{$step->id}/complete", [
        'structured_output' => $output,
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        'model_usage' => ['claude-sonnet-5-5' => ['inputTokens' => 10, 'outputTokens' => 5, 'costUSD' => 0.1]],
        'total_cost_usd_estimate' => 0.1,
        'num_turns' => 2,
        'session_id' => (string) $step->session_id,
    ], ['Authorization' => 'Bearer '.config('orbit.service_token'), 'X-Capability-Token' => $t->agent->startFor($step->id)->capabilityToken])->assertOk();

    return apStep($run, $key);
}

/** A W2 run waiting at its `approval:brief` gate. */
function apGatedRun(object $t, string $key = 'ap-run-1'): WorkflowRun
{
    $run = app(StartWorkflowRun::class)->handle('occasion_brief', $t->client, ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], $key, 'system');
    apFinish($t, $run, 'discover', apDiscover());
    apFinish($t, $run, 'assess', apAssess());

    return $run;
}

function apPending(WorkflowRun $run): Approval
{
    return asOwner(fn () => Approval::query()->where('run_id', $run->id)->where('status', 'pending')->sole());
}

function apDecide(object $t, array $body, string $key = 'decision-1', ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? $t->owner)->postJson('/api/v1/approvals', $body, ['Idempotency-Key' => $key]);
}

/** @return list<string> */
function apEventTypes(WorkflowRun $run, int $after = 0): array
{
    return asOwner(fn () => Event::query()->where('run_id', $run->id)->where('seq', '>', $after)->orderBy('seq')->get()
        ->map(fn (Event $e): string => $e->type instanceof BackedEnum ? (string) $e->type->value : (string) $e->type)->all());
}

function apLastSeq(): int
{
    return (int) asOwner(fn () => DB::table('events')->max('seq'));
}

it('creates the pending approval and approval.requested in the transaction that completes the gated step', function (): void {
    $run = apGatedRun($this);
    $assess = apStep($run, 'assess');
    $approval = apPending($run);

    expect([$approval->kind, $approval->subject_type, $approval->subject_id, $approval->step_id, $approval->client_id, $approval->round])
        ->toBe(['brief', 'step_output', $assess->id, $assess->id, $this->client->id, 0])
        ->and($assess->awaiting_approval_kind)->toBe('brief')
        ->and(apRun($run)->status)->toBe('awaiting_approval');
    $event = asOwner(fn () => Event::query()->where('type', 'approval.requested')->sole());
    expect($event->payload)->toEqual(['approval_id' => $approval->id, 'kind' => 'brief', 'subject_type' => 'step_output', 'subject_id' => $assess->id, 'round' => 0, 'artifact_ids' => []])
        ->and([$event->step_id, $event->role_key, $event->run_id])->toBe([$assess->id, 'strategist', $run->id]);
});

it('approves: the marker clears, approval.recorded, and the run completes approved when nothing follows', function (): void {
    $run = apGatedRun($this);
    $approval = apPending($run);
    $seq = apLastSeq();

    apDecide($this, ['approval_id' => $approval->id, 'decision' => 'approve', 'note' => null, 'reason_code' => null])
        ->assertOk()
        ->assertJsonPath('data', ['approval_id' => $approval->id, 'status' => 'approved', 'run_id' => $run->id, 'run_status' => 'completed', 'run_outcome' => 'approved', 'next_step_id' => null]);

    $final = apRun($run);
    $stored = asOwner(fn () => Approval::query()->findOrFail($approval->id));
    expect([$final->status, $final->outcome, $final->finished_at !== null])->toBe(['completed', 'approved', true])
        ->and(apStep($run, 'assess')->awaiting_approval_kind)->toBeNull()
        ->and([$stored->status, $stored->decided_by, $stored->decided_at !== null])->toBe(['approved', $this->owner->id, true])
        ->and(apEventTypes($run, $seq))->toBe(['approval.recorded', 'run.completed']);
    $recorded = asOwner(fn () => Event::query()->where('type', 'approval.recorded')->sole());
    expect([$recorded->actor, $recorded->payload['decision'], $recorded->step_id])->toBe(["user:{$this->owner->id}", 'approved', $approval->step_id]);
    $completed = asOwner(fn () => Event::query()->where('type', 'run.completed')->sole());
    expect([$completed->payload['outcome'], $completed->payload['approval_id']])->toBe(['approved', $approval->id]);
});

it('approves with steps still to run: the run goes back to running and dependents may queue', function (): void {
    // A two-step agency definition whose gated first step has a dependent.
    $dir = sys_get_temp_dir().'/orbit-ap-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $definition = json_decode((string) file_get_contents(database_path('workflows/occasion_brief.json')), true);
    $definition['key'] = 'gated_first';
    $definition['steps'][0]['gate'] = 'approval:brief';
    $definition['steps'][1]['gate'] = 'none';
    file_put_contents("{$dir}/gated_first.json", json_encode($definition));
    app(LoadWorkflowDefinitions::class)->handle($dir);
    $run = app(StartWorkflowRun::class)->handle('gated_first', $this->client, ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], 'ap-gated-first', 'system');
    apFinish($this, $run, 'discover', apDiscover());
    app(StartReadySteps::class)->handle();
    expect(apStep($run, 'assess')->status)->toBe('pending'); // held by the owed approval

    apDecide($this, ['approval_id' => apPending($run)->id, 'decision' => 'approve'])->assertOk()->assertJsonPath('data.run_status', 'running');
    $tick = app(StartReadySteps::class)->handle();
    expect($tick['queued'])->toBe([apStep($run, 'assess')->id])->and(apStep($run, 'assess')->status)->toBe('running');
});

it('rejects: open steps are cancelled and the run completes with outcome rejected', function (): void {
    $run = apGatedRun($this);
    $approval = apPending($run);

    apDecide($this, ['approval_id' => $approval->id, 'decision' => 'reject', 'note' => 'Newroz is already covered by the client.', 'reason_code' => 'not_needed'])
        ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.run_outcome', 'rejected');

    $stored = asOwner(fn () => Approval::query()->findOrFail($approval->id));
    expect([apRun($run)->status, apRun($run)->outcome])->toBe(['completed', 'rejected'])
        ->and([$stored->reason_code, $stored->decision_note])->toBe(['not_needed', 'Newroz is already covered by the client.']);
    $completed = asOwner(fn () => Event::query()->where('type', 'run.completed')->sole());
    expect([$completed->payload['outcome'], $completed->payload['reason_code']])->toBe(['rejected', 'not_needed']);
});

it('revises once: a new attempt is queued with the owner note in its own untrusted section', function (): void {
    $run = apGatedRun($this);
    $approval = apPending($run);
    $first = apStep($run, 'assess');
    $seq = apLastSeq();

    $res = apDecide($this, ['approval_id' => $approval->id, 'decision' => 'revise', 'note' => 'Use a Newroz picnic angle instead.', 'reason_code' => 'wrong_angle'])->assertOk();
    $retry = apStep($run, 'assess');
    expect($res->json('data'))->toMatchArray(['status' => 'revise_requested', 'run_status' => 'running', 'next_step_id' => $retry->id])
        ->and([$retry->attempt, $retry->status])->toBe([2, 'queued'])
        ->and(asOwner(fn () => RunStep::query()->findOrFail($first->id))->awaiting_approval_kind)->toBeNull()
        ->and(apEventTypes($run, $seq))->toBe(['approval.recorded', 'revision.started', 'step.queued']);

    // The retry starts with the note under untrusted.revision_requests, not as instructions.
    app(StartReadySteps::class)->handle();
    $pack = asOwner(fn () => ContextPack::query()->where('step_id', $retry->id)->sole());
    $revision = $pack->content['untrusted']['revision_requests'][0];
    expect($revision)->toMatchArray(['approval_id' => $approval->id, 'round' => 1, 'reason_code' => 'wrong_angle', 'note' => 'Use a Newroz picnic angle instead.', 'previous_step_id' => $first->id])
        ->and($revision['previous_output']['recommendations'][0]['angle'])->toBe('Kulicha for the family table')
        ->and($pack->content['untrusted']['revision_notice'])->toContain('owner')
        ->and($pack->content['step'])->not->toHaveKey('revision_requests')
        ->and($pack->content['untrusted']['handoffs'][0]['from_step_key'])->toBe('discover');

    // The revised output owes a new approval, round 1.
    $test = $this;
    test()->flushHeaders()->postJson("/internal/v1/steps/{$retry->id}/complete", [
        'structured_output' => apAssess('Newroz picnic'), 'usage' => [], 'model_usage' => [], 'total_cost_usd_estimate' => 0, 'num_turns' => 1, 'session_id' => (string) apStep($run, 'assess')->session_id,
    ], ['Authorization' => 'Bearer '.config('orbit.service_token'), 'X-Capability-Token' => $test->agent->startFor($retry->id)->capabilityToken])->assertOk();
    $second = apPending($run);
    expect([$second->step_id, $second->round, apRun($run)->status])->toBe([$retry->id, 1, 'awaiting_approval']);
});

it('revises twice: the second revise creates the attempt blocked for a human (rule 9)', function (): void {
    $run = apGatedRun($this);
    apDecide($this, ['approval_id' => apPending($run)->id, 'decision' => 'revise', 'note' => 'Picnic angle.', 'reason_code' => 'wrong_angle'], 'rev-1')->assertOk();
    apFinish($this, $run, 'assess', apAssess('Newroz picnic'));
    $second = apPending($run);

    $res = apDecide($this, ['approval_id' => $second->id, 'decision' => 'revise', 'note' => 'Still not right.', 'reason_code' => 'off_brief'], 'rev-2')->assertOk();
    $third = apStep($run, 'assess');
    expect($res->json('data'))->toMatchArray(['status' => 'revise_requested', 'run_status' => 'blocked', 'next_step_id' => $third->id])
        ->and([$third->attempt, $third->status, apRun($run)->status])->toBe([3, 'blocked', 'blocked']);
    $blocker = asOwner(fn () => Blocker::query()->where('step_id', $third->id)->sole());
    expect([$blocker->reason_code, $blocker->detail['approval_id'], $blocker->detail['revision_limit']])->toBe(['human', $second->id, 1])
        ->and(asOwner(fn () => Event::query()->where('type', 'revision.started')->count()))->toBe(1);
    // The dispatcher never starts it.
    app(StartReadySteps::class)->handle();
    expect(apStep($run, 'assess')->status)->toBe('blocked');
});

it('is idempotent on the key: a replay answers the same, a different body or approval conflicts', function (): void {
    $run = apGatedRun($this);
    $approval = apPending($run);
    $body = ['approval_id' => $approval->id, 'decision' => 'approve'];

    $first = apDecide($this, $body, 'same-key')->assertOk()->json('data');
    $events = asOwner(fn () => Event::query()->count());
    expect(apDecide($this, $body, 'same-key')->assertOk()->json('data'))->toBe($first)
        ->and(asOwner(fn () => Event::query()->count()))->toBe($events);
    apDecide($this, ['approval_id' => $approval->id, 'decision' => 'reject', 'note' => 'x', 'reason_code' => 'other'], 'same-key')
        ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    // A new key on a decided approval: already decided.
    apDecide($this, $body, 'other-key')->assertStatus(409)->assertJsonPath('error.code', 'approval_decided');

    // The key is bound to the first approval it decided.
    $run2 = apGatedRun($this, 'ap-run-2');
    apDecide($this, ['approval_id' => apPending($run2)->id, 'decision' => 'approve'], 'same-key')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    apDecide($this, $body, '')->assertStatus(422);
});

it('validates the decision body', function (array $body, string $field): void {
    $approval = apPending(apGatedRun($this));
    apDecide($this, ['approval_id' => $approval->id] + $body)->assertStatus(422)->assertJsonPath('error.code', 'invalid_input')->assertJsonStructure(['error' => ['fields' => [$field]]]);
})->with([
    'unknown decision' => [['decision' => 'maybe'], 'decision'],
    'reject without reason' => [['decision' => 'reject', 'note' => 'no'], 'reason_code'],
    'revise without note' => [['decision' => 'revise', 'reason_code' => 'other'], 'note'],
    'unknown reason' => [['decision' => 'reject', 'note' => 'n', 'reason_code' => 'bored'], 'reason_code'],
    'approve with reason' => [['decision' => 'approve', 'reason_code' => 'other'], 'reason_code'],
    'note too long' => [['decision' => 'revise', 'reason_code' => 'other', 'note' => str_repeat('a', 2001)], 'note'],
]);

it('lets only roles that may decide internal gates record a decision', function (Role $role, int $status): void {
    $approval = apPending(apGatedRun($this));
    $user = asOwner(fn () => User::factory()->role($role)->create());
    if ($role === Role::ClientViewer) {
        asOwner(fn () => ClientMember::query()->create(['client_id' => $this->client->id, 'user_id' => $user->id, 'can_approve' => true]));
    }
    apDecide($this, ['approval_id' => $approval->id, 'decision' => 'approve'], 'perm', $user)->assertStatus($status);
    expect(asOwner(fn () => Approval::query()->findOrFail($approval->id))->status)->toBe($status === 200 ? 'approved' : 'pending');
})->with([
    'owner' => [Role::Owner, 200],
    'producer' => [Role::Producer, 403],
    'editor' => [Role::Editor, 404],
    'client viewer of the client (portal approvals are p4)' => [Role::ClientViewer, 403],
]);

it('isolates approvals by client with row-level security', function (): void {
    $approval = apPending(apGatedRun($this));
    $other = makeClient('Other Client');

    $seen = app(DatabaseScope::class)->runAsClient(ClientId::fromString($other->id), fn () => [
        Approval::query()->count(),
        DB::table('approvals')->count(),
        DB::table('approvals')->where('id', $approval->id)->update(['decision_note' => 'x']),
    ]);
    expect($seen)->toBe([0, 0, 0]);
    $own = app(DatabaseScope::class)->runAsClient(ClientId::fromString($this->client->id), fn () => Approval::query()->count());
    expect($own)->toBe(1);
    // No scope set: nothing visible.
    expect(DB::table('approvals')->count())->toBe(0);
});

it('keeps a decision immutable and refuses deletes', function (): void {
    $run = apGatedRun($this);
    $approval = apPending($run);
    apDecide($this, ['approval_id' => $approval->id, 'decision' => 'approve'])->assertOk();

    expect(fn () => asOwner(fn () => DB::table('approvals')->where('id', $approval->id)->update(['status' => 'rejected'])))->toThrow(QueryException::class);
    expect(fn () => asOwner(fn () => DB::table('approvals')->where('id', $approval->id)->delete()))->toThrow(QueryException::class);
});

it('withdraws pending approvals when the run is cancelled', function (): void {
    $run = apGatedRun($this);
    $approval = apPending($run);
    app(CancelRun::class)->handle($run->id, "user:{$this->owner->id}", $this->owner->id, 'test');

    expect(asOwner(fn () => Approval::query()->findOrFail($approval->id))->status)->toBe('cancelled');
    apDecide($this, ['approval_id' => $approval->id, 'decision' => 'approve'])->assertStatus(409)->assertJsonPath('error.code', 'approval_decided');
});

it('shows pending approvals in the counter, the office snapshot and the panel now tab', function (): void {
    $run = apGatedRun($this);
    $approval = apPending($run);
    $assess = apStep($run, 'assess');

    $this->actingAs($this->owner)->getJson('/api/v1/dashboard/counters')->assertOk()->assertJsonPath('data.approvals_waiting', ['available' => true, 'value' => 1]);
    $pending = $this->actingAs($this->owner)->getJson('/api/v1/office/snapshot')->assertOk()->json('data.pending_approvals');
    expect($pending)->toHaveCount(1)
        ->and(array_diff_key($pending[0], ['created_at' => true]))->toBe(['id' => $approval->id, 'kind' => 'brief', 'run_id' => $run->id, 'step_id' => $assess->id, 'role_key' => 'strategist', 'client_id' => $this->client->id])
        ->and($pending[0]['created_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/');
    $now = $this->actingAs($this->owner)->getJson('/api/v1/roles/strategist?tab=now')->assertOk()->json('data.data.steps');
    expect($now[0])->toMatchArray(['step_id' => $assess->id, 'awaiting_approval_kind' => 'brief', 'approval_id' => $approval->id]);
    $this->actingAs($this->owner)->getJson("/api/v1/roles/strategist?tab=step&step={$assess->id}")->assertOk()->assertJsonPath('data.data.step.approval_id', $approval->id);

    // An editor sees no client rows: no approvals counted.
    $editor = asOwner(fn () => User::factory()->role(Role::Editor)->create());
    expect(app(UserDatabaseScope::class)->run($editor, fn () => DB::table('approvals')->count()))->toBe(0);

    apDecide($this, ['approval_id' => $approval->id, 'decision' => 'approve'])->assertOk();
    $this->actingAs($this->owner)->getJson('/api/v1/dashboard/counters')->assertJsonPath('data.approvals_waiting.value', 0);
    $this->actingAs($this->owner)->getJson('/api/v1/office/snapshot')->assertJsonPath('data.pending_approvals', []);
});
