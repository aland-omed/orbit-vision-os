<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Testing\TestingServiceProvider;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\Handoff;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const OFFICE_TEST_URL = '/api/v1/testing/office';

function officeTestOwner(Role $role = Role::Owner): User
{
    return asOwner(fn () => User::factory()->role($role)->create());
}

function enableOfficeTesting(): void
{
    config(['orbit.testing_endpoints' => true]);
    TestingServiceProvider::registerRoutes(app());
}

/** @param array<string, mixed> $body */
function officeFire(User $user, array $body, ?string $key = null): TestResponse
{
    return test()->actingAs($user)->postJson(OFFICE_TEST_URL, $body, ['Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

/**
 * @param  array<string, mixed>  $body
 * @return array{seq: int, run_id: string, step_id: string|null}
 */
function officeFired(User $user, array $body): array
{
    $res = officeFire($user, $body);
    $res->assertStatus(201);

    return $res->json('data');
}

function officeEventSeq(string $type, ?string $stepId = null, ?string $runId = null): int
{
    return (int) asOwner(fn () => Event::query()->where('type', $type)
        ->when($stepId !== null, fn ($q) => $q->where('step_id', $stepId))
        ->when($runId !== null, fn ($q) => $q->where('run_id', $runId))
        ->max('seq'));
}

function officeStepRow(string $runId, string $key): RunStep
{
    return asOwner(fn () => RunStep::query()->where('run_id', $runId)->where('key', $key)->sole());
}

/** @return array<string, string> role key => office state */
function officeStates(User $owner): array
{
    return collect(test()->actingAs($owner)->getJson('/api/v1/office/snapshot')->assertOk()->json('data.roles'))
        ->mapWithKeys(fn (array $r): array => [$r['key'] => $r['state']])->all();
}

beforeEach(function (): void {
    fakeAgent();
});

it('drives a testing run through the engine so rows, events and the snapshot agree', function (): void {
    enableOfficeTesting();
    $owner = officeTestOwner();
    $fake = fakeAgent();

    $run = officeFired($owner, ['action' => 'run.create']);
    $runRow = asOwner(fn () => WorkflowRun::query()->findOrFail($run['run_id']));
    $client = asOwner(fn () => Client::query()->where('slug', 'office-e2e')->sole());
    expect($runRow->definition_key)->toBe('testing_office')
        ->and($runRow->status)->toBe('queued')
        ->and($runRow->client_id)->toBe($client->id)
        ->and($client->name)->toBe('Office e2e')
        ->and($run['seq'])->toBe(officeEventSeq('run.created', runId: $run['run_id']))
        ->and($run['step_id'])->toBeNull()
        ->and(asOwner(fn () => RunStep::query()->where('run_id', $run['run_id'])->orderBy('created_at')->orderBy('id')->pluck('status', 'role_key')->all()))
        ->toBe(['researcher' => 'queued', 'strategist' => 'pending', 'writer' => 'pending', 'reviewer' => 'pending']);

    // The first step was queued by StartWorkflowRun; step.queue names it.
    $research = officeFired($owner, ['action' => 'step.queue', 'run_id' => $run['run_id'], 'step' => 'research']);
    expect($research['step_id'])->toBe(officeStepRow($run['run_id'], 'research')->id)
        ->and($research['seq'])->toBe(officeEventSeq('step.queued', $research['step_id']))
        ->and(officeStates($owner)['researcher'])->toBe('queued');

    // A step whose input is not done cannot be queued.
    officeFire($owner, ['action' => 'step.queue', 'run_id' => $run['run_id'], 'step' => 'strategy'])
        ->assertStatus(409)->assertJsonPath('error.code', 'inputs_open');

    $started = officeFired($owner, ['action' => 'step.start', 'step_id' => $research['step_id'], 'model' => 'claude-sonnet-5-5']);
    $step = officeStepRow($run['run_id'], 'research');
    expect($step->status)->toBe('running')
        ->and($step->session_id)->toBe("office-test:{$step->id}:1")
        ->and($step->start_count)->toBe(1)
        ->and($step->context_pack_id)->not->toBeNull()
        ->and($step->max_budget_usd)->toBe('0.100000')
        ->and(asOwner(fn () => CapabilityToken::query()->where('step_id', $step->id)->whereNull('revoked_at')->count()))->toBe(1)
        ->and(asOwner(fn () => WorkflowRun::query()->findOrFail($run['run_id'])->status))->toBe('running')
        ->and($started['seq'])->toBe(officeEventSeq('step.started', $step->id))
        ->and(asOwner(fn () => Event::query()->where('seq', $started['seq'])->sole()->payload))->toMatchArray(['model' => 'claude-sonnet-5-5', 'start' => 1])
        ->and(officeStates($owner))->toMatchArray(['researcher' => 'working', 'strategist' => 'idle']);

    $tool = officeFired($owner, ['action' => 'tool.invoke', 'step_id' => $step->id, 'tool' => 'mcp__orbit__web_search', 'ok' => true, 'duration_ms' => 640]);
    $toolEvent = asOwner(fn () => Event::query()->where('seq', $tool['seq'])->sole());
    expect($toolEvent->type->value)->toBe('tool.invoked')
        ->and($toolEvent->source->value)->toBe('agent_sdk_hook')
        ->and($toolEvent->actor)->toBe('role:researcher')
        ->and($toolEvent->client_id)->toBe($client->id)
        ->and($toolEvent->payload)->toEqual(['tool' => 'mcp__orbit__web_search', 'ok' => true, 'duration_ms' => 640]);

    $done = officeFired($owner, ['action' => 'step.complete', 'step_id' => $step->id, 'summary_for_next_role' => 'Five occasions with sources']);
    $strategy = officeStepRow($run['run_id'], 'strategy');
    $handoff = asOwner(fn () => Handoff::query()->where('from_step_id', $step->id)->sole());
    expect(asOwner(fn () => $step->refresh()->status))->toBe('completed')
        ->and($done['seq'])->toBe(officeEventSeq('step.completed', $step->id))
        ->and($handoff->to_step_id)->toBe($strategy->id)
        ->and($handoff->summary)->toBe('Five occasions with sources')
        ->and(asOwner(fn () => CapabilityToken::query()->where('step_id', $step->id)->whereNull('revoked_at')->count()))->toBe(0)
        // The dispatcher promoted the strategy step after the completion, but never starts it.
        ->and($strategy->status)->toBe('queued')
        ->and($fake->starts)->toBe([]);

    $handoffRes = officeFired($owner, ['action' => 'handoff.create', 'from_step_id' => $step->id, 'to_step_id' => $strategy->id]);
    $handoffEvent = asOwner(fn () => Event::query()->where('seq', $handoffRes['seq'])->sole());
    expect($handoffEvent->type->value)->toBe('handoff.created')
        ->and($handoffEvent->payload)->toMatchArray(['handoff_id' => $handoff->id, 'from_role' => 'researcher', 'to_role' => 'strategist'])
        ->and($handoffRes['seq'])->toBeGreaterThan($done['seq']);
    officeFire($owner, ['action' => 'run.complete', 'run_id' => $run['run_id']])->assertStatus(409)->assertJsonPath('error.code', 'run_not_completed');

    foreach (['strategy', 'write', 'review'] as $key) {
        $queued = officeFired($owner, ['action' => 'step.queue', 'run_id' => $run['run_id'], 'step' => $key]);
        officeFired($owner, ['action' => 'step.start', 'step_id' => $queued['step_id']]);
        officeFired($owner, ['action' => 'step.complete', 'step_id' => $queued['step_id']]);
    }

    $completed = officeFired($owner, ['action' => 'run.complete', 'run_id' => $run['run_id']]);
    expect(asOwner(fn () => WorkflowRun::query()->findOrFail($run['run_id'])->status))->toBe('completed')
        ->and($completed['seq'])->toBe(officeEventSeq('run.completed', runId: $run['run_id']))
        ->and(asOwner(fn () => Handoff::query()->where('run_id', $run['run_id'])->count()))->toBe(3)
        ->and(array_unique(array_values(officeStates($owner))))->toBe(['idle'])
        ->and(test()->actingAs($owner)->getJson('/api/v1/office/snapshot')->json('data.active_runs'))->toBe([]);
});

it('blocks a step through BlockStep and cancels the run through CancelRun', function (): void {
    enableOfficeTesting();
    $owner = officeTestOwner();
    $run = officeFired($owner, ['action' => 'run.create']);
    $research = officeFired($owner, ['action' => 'step.queue', 'run_id' => $run['run_id'], 'step' => 'research']);

    $blocked = officeFired($owner, ['action' => 'step.block', 'step_id' => $research['step_id'], 'reason_code' => 'budget']);
    $blocker = asOwner(fn () => Blocker::query()->where('step_id', $research['step_id'])->sole());
    expect(officeStepRow($run['run_id'], 'research')->status)->toBe('blocked')
        ->and(asOwner(fn () => WorkflowRun::query()->findOrFail($run['run_id'])->status))->toBe('blocked')
        ->and($blocker->reason_code)->toBe('budget')
        ->and($blocker->detail)->toBe(['office_test' => true])
        ->and($blocked['seq'])->toBe(officeEventSeq('step.blocked', $research['step_id']))
        ->and(asOwner(fn () => Event::query()->where('seq', $blocked['seq'])->sole()->payload['reason_code']))->toBe('budget')
        ->and(officeStates($owner)['researcher'])->toBe('blocked');

    // Blocked is not queued: the state machine refuses the start.
    officeFire($owner, ['action' => 'step.start', 'step_id' => $research['step_id']])->assertStatus(409)->assertJsonPath('error.code', 'illegal_transition');
    // `paused` comes only from the real pause.
    officeFire($owner, ['action' => 'step.block', 'step_id' => $research['step_id'], 'reason_code' => 'paused'])->assertStatus(422);

    $cancelled = officeFired($owner, ['action' => 'run.cancel', 'run_id' => $run['run_id']]);
    expect(asOwner(fn () => WorkflowRun::query()->findOrFail($run['run_id'])->status))->toBe('cancelled')
        ->and(asOwner(fn () => RunStep::query()->where('run_id', $run['run_id'])->pluck('status')->unique()->all()))->toBe(['cancelled'])
        ->and($cancelled['seq'])->toBe(officeEventSeq('run.cancelled', runId: $run['run_id']))
        ->and(array_unique(array_values(officeStates($owner))))->toBe(['idle']);
});

it('refuses a start while AI is paused and leaves the step queued', function (): void {
    enableOfficeTesting();
    $owner = officeTestOwner();
    $run = officeFired($owner, ['action' => 'run.create']);
    $research = officeFired($owner, ['action' => 'step.queue', 'run_id' => $run['run_id'], 'step' => 'research']);
    asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));

    officeFire($owner, ['action' => 'step.start', 'step_id' => $research['step_id']])->assertStatus(409)->assertJsonPath('error.code', 'ai_paused');
    expect(officeStepRow($run['run_id'], 'research')->status)->toBe('queued')
        ->and(officeEventSeq('step.started', $research['step_id']))->toBe(0);
});

it('never lets the dispatcher start a testing step', function (): void {
    enableOfficeTesting();
    $owner = officeTestOwner();
    $fake = fakeAgent();
    $run = officeFired($owner, ['action' => 'run.create']);

    app(StartReadySteps::class)->handle();

    expect($fake->starts)->toBe([])
        ->and(officeStepRow($run['run_id'], 'research')->status)->toBe('queued');
});

it('only touches runs of testing definitions', function (): void {
    enableOfficeTesting();
    $owner = officeTestOwner();
    asOwner(fn () => app(LoadWorkflowDefinitions::class)->handle());
    $real = app(StartWorkflowRun::class)->handle('occasion_brief', makeClient('Real client'), ['kind' => 'manual'], (string) Str::uuid7());
    $step = officeStepRow($real->id, 'discover');
    $before = asOwner(fn () => [$step->refresh()->status, $real->refresh()->status]);

    officeFire($owner, ['action' => 'step.start', 'step_id' => $step->id])->assertNotFound()->assertJsonPath('error.code', 'not_found');
    officeFire($owner, ['action' => 'run.cancel', 'run_id' => $real->id])->assertNotFound();
    expect(asOwner(fn () => [$step->refresh()->status, $real->refresh()->status]))->toBe($before)
        ->and(officeEventSeq('run.cancelled', runId: $real->id))->toBe(0);
});

it('is idempotent per Idempotency-Key and refuses a reused key with a different body', function (): void {
    enableOfficeTesting();
    $owner = officeTestOwner();
    $key = (string) Str::uuid7();

    $first = officeFire($owner, ['action' => 'run.create'], $key)->assertStatus(201);
    $again = officeFire($owner, ['action' => 'run.create'], $key)->assertStatus(201);
    expect($again->json())->toBe($first->json())
        ->and(asOwner(fn () => WorkflowRun::query()->count()))->toBe(1)
        ->and(asOwner(fn () => Event::query()->where('type', 'run.created')->count()))->toBe(1);

    $runId = $first->json('data.run_id');
    $step = officeFired($owner, ['action' => 'step.queue', 'run_id' => $runId, 'step' => 'research']);
    officeFired($owner, ['action' => 'step.start', 'step_id' => $step['step_id']]);
    $toolKey = (string) Str::uuid7();
    $tool = officeFire($owner, ['action' => 'tool.invoke', 'step_id' => $step['step_id'], 'tool' => 'web_fetch'], $toolKey)->assertStatus(201);
    officeFire($owner, ['action' => 'tool.invoke', 'step_id' => $step['step_id'], 'tool' => 'web_fetch'], $toolKey)->assertStatus(201)->assertExactJson($tool->json());
    expect(asOwner(fn () => Event::query()->where('type', 'tool.invoked')->count()))->toBe(1);

    // A start replayed under a new key finds the step already running on its test session.
    $startAgain = officeFired($owner, ['action' => 'step.start', 'step_id' => $step['step_id']]);
    expect($startAgain['seq'])->toBe(officeEventSeq('step.started', $step['step_id']))
        ->and(asOwner(fn () => Event::query()->where('type', 'step.started')->count()))->toBe(1);

    officeFire($owner, ['action' => 'step.complete', 'step_id' => $step['step_id']], $key)
        ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    $this->actingAs($owner)->postJson(OFFICE_TEST_URL, ['action' => 'run.create'])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_input');
});

it('answers 403 to anyone but the owner and 401 without a session', function (Role $role): void {
    enableOfficeTesting();
    officeFire(officeTestOwner($role), ['action' => 'run.create'])->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    expect(asOwner(fn () => WorkflowRun::query()->count()))->toBe(0);
})->with([Role::Producer, Role::Videographer, Role::Editor, Role::ClientViewer]);

it('answers 401 without a session', function (): void {
    enableOfficeTesting();
    $this->postJson(OFFICE_TEST_URL, ['action' => 'run.create'], ['Idempotency-Key' => 'k'])->assertUnauthorized();
});

it('does not exist when testing endpoints are off', function (): void {
    // The default: ORBIT_TESTING_ENDPOINTS unset, so boot registered nothing.
    expect(config('orbit.testing_endpoints'))->toBeFalse();
    officeFire(officeTestOwner(), ['action' => 'run.create'])->assertNotFound()->assertJsonPath('error.code', 'not_found');
    expect(asOwner(fn () => WorkflowRun::query()->count()))->toBe(0);
});

it('does not exist in production even with the flag on', function (): void {
    // Outside the testing environment CSRF applies again; the point here is the 404.
    $this->withoutMiddleware(PreventRequestForgery::class);
    config(['orbit.testing_endpoints' => true]);
    app()['env'] = 'production';
    TestingServiceProvider::registerRoutes(app());
    expect(TestingServiceProvider::enabled(app()))->toBeFalse();
    officeFire(officeTestOwner(), ['action' => 'run.create'])->assertNotFound();

    // A route registered earlier (a cached route table) is refused by the controller too.
    app()['env'] = 'testing';
    TestingServiceProvider::registerRoutes(app());
    app()['env'] = 'production';
    officeFire(officeTestOwner(), ['action' => 'run.create'])->assertNotFound();
    app()['env'] = 'testing';
    expect(asOwner(fn () => WorkflowRun::query()->count()))->toBe(0);
});

it('never sends a testing step left starting to the agent service (M1)', function (): void {
    enableOfficeTesting();
    $owner = officeTestOwner();
    $fake = fakeAgent();
    $run = officeFired($owner, ['action' => 'run.create']);
    $step = officeStepRow($run['run_id'], 'research');
    // Starting: running, a start counted, no session stored.
    asOwner(fn () => $step->update(['status' => 'running', 'start_count' => 1, 'start_attempts' => 1, 'started_at' => now()]));

    foreach (range(1, StartReadySteps::MAX_START_ATTEMPTS + 1) as $tick) {
        app(StartReadySteps::class)->handle();
    }

    $step = officeStepRow($run['run_id'], 'research');
    expect($fake->starts)->toBe([])
        ->and($fake->interrupts)->toBe([])
        ->and([$step->status, $step->session_id, $step->start_attempts])->toBe(['running', null, 1]);
});

it('ends a running step\'s test session when it is blocked and accepts only queued or running steps (L6)', function (): void {
    enableOfficeTesting();
    $owner = officeTestOwner();
    $run = officeFired($owner, ['action' => 'run.create']);
    $research = officeFired($owner, ['action' => 'step.queue', 'run_id' => $run['run_id'], 'step' => 'research']);
    officeFired($owner, ['action' => 'step.start', 'step_id' => $research['step_id']]);

    officeFired($owner, ['action' => 'step.block', 'step_id' => $research['step_id'], 'reason_code' => 'policy']);
    $step = officeStepRow($run['run_id'], 'research');
    expect($step->status)->toBe('blocked')
        ->and($step->reservation_released_at)->not->toBeNull()
        ->and(asOwner(fn () => CapabilityToken::query()->where('step_id', $step->id)->whereNull('revoked_at')->count()))->toBe(0);

    // Pending (inputs open) and finished steps are refused, and nothing is written.
    $strategy = officeStepRow($run['run_id'], 'strategy');
    officeFire($owner, ['action' => 'step.block', 'step_id' => $strategy->id, 'reason_code' => 'policy'])
        ->assertStatus(409)->assertJsonPath('error.code', 'illegal_transition');
    officeFire($owner, ['action' => 'step.block', 'step_id' => $research['step_id'], 'reason_code' => 'budget'])
        ->assertStatus(409)->assertJsonPath('error.code', 'illegal_transition');
    officeFired($owner, ['action' => 'run.cancel', 'run_id' => $run['run_id']]);
    officeFire($owner, ['action' => 'step.block', 'step_id' => $research['step_id'], 'reason_code' => 'policy'])
        ->assertStatus(409)->assertJsonPath('error.code', 'illegal_transition');
    expect(asOwner(fn () => Blocker::query()->where('run_id', $run['run_id'])->count()))->toBe(1)
        ->and(officeStepRow($run['run_id'], 'strategy')->status)->toBe('cancelled');
});

it('starts testing definitions only through handleTesting (L9)', function (): void {
    asOwner(fn () => app(LoadWorkflowDefinitions::class)->handle(database_path('workflows/testing')));
    asOwner(fn () => app(LoadWorkflowDefinitions::class)->handle());
    $client = makeClient('Any client');

    expect(fn () => app(StartWorkflowRun::class)->handle('testing_office', $client, ['kind' => 'manual'], (string) Str::uuid7()))
        ->toThrow(InvalidArgumentException::class, 'testing definition')
        ->and(fn () => app(StartWorkflowRun::class)->handleTesting('occasion_brief', $client, ['kind' => 'office_test'], (string) Str::uuid7(), 'system'))
        ->toThrow(InvalidArgumentException::class, 'not a testing definition')
        ->and(asOwner(fn () => WorkflowRun::query()->count()))->toBe(0);
});
