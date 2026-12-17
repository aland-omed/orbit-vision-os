<?php

declare(strict_types=1);

use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Application\CancelRun;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\RecoverInterruptedRuns;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\ContextPack;
use App\Modules\Workflows\Infrastructure\DispatchReadySteps;
use App\Modules\Workflows\Infrastructure\Handoff;
use App\Modules\Workflows\Infrastructure\InterruptAgentStep;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * p1.workflow_engine_v0 acceptance: W2 occasion_brief through the dispatcher with a FakeAgentService,
 * covering the happy path, invalid output, cancellation and recovery after a stale heartbeat.
 * Budget exceeded, pause and test mode are in DispatcherTest.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    app(LoadWorkflowDefinitions::class)->handle();
    $this->client = makeClient('Hawler Bakery');
});

function w2Run(object $t, string $key = 'w2-test-1'): WorkflowRun
{
    return app(StartWorkflowRun::class)->handle('occasion_brief', $t->client, ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], $key, 'system');
}

function w2Tick(): array
{
    return app(StartReadySteps::class)->handle();
}

function w2Step(WorkflowRun $run, string $key): RunStep
{
    return asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', $key)->orderByDesc('attempt')->firstOrFail());
}

/** @return array<string, mixed> */
function discoverOutput(): array
{
    return [
        'summary_for_next_role' => 'Newroz (21 March, approved, gov.krd) is the strongest fit; Kurdish Language Day needs confirmation.',
        'output' => [
            'window' => ['from' => '2027-03-01', 'to' => '2027-05-31'],
            'occasions' => [[
                'name' => 'Newroz', 'occasion_id' => null, 'date' => '2027-03-21', 'tier' => 'krg', 'status' => 'approved',
                'requires_announcement' => false, 'relevance' => 'The biggest seasonal moment for a Erbil bakery.',
                'sources' => [['url' => 'https://gov.krd/english/news/newroz', 'fetched_at' => '2027-02-01T10:00:00Z', 'source_id' => null]],
            ]],
            'memo_artifact_id' => null, 'coverage' => ['registry' => 'empty', 'web_search' => 'not_configured', 'web_fetch' => 'used'],
        ],
        'evidence' => [['kind' => 'source', 'id' => 'src-newroz'], ['kind' => 'artifact', 'id' => '019a4b2c-7d20-7a3e-9f00-1c2d3e4f5a60']],
        'confidence' => 'medium',
        'open_questions' => [],
        'requests' => [],
    ];
}

/** @return array<string, mixed> */
function assessOutput(): array
{
    return [
        'summary_for_next_role' => 'Recommend a Newroz carousel two weeks ahead.',
        'output' => [
            'recommendations' => [[
                'occasion' => 'Newroz', 'date' => '2027-03-21', 'angle' => 'Kulicha for the family table', 'rationale' => 'Approved date, strong local fit.',
                'formats' => ['carousel'], 'lead_time_days' => 14, 'risks' => [], 'occasion_id' => null, 'source_ids' => [],
            ]],
            'not_recommended' => [],
            'strategy_artifact_id' => null,
        ],
        'evidence' => [['kind' => 'source', 'id' => 'src-newroz']],
        'confidence' => 'high',
        'open_questions' => [],
        'requests' => [],
    ];
}

/** @param array<string, mixed> $structuredOutput */
function completionBody(array $structuredOutput, string $session, string $cost = '0.42'): array
{
    return [
        'structured_output' => $structuredOutput,
        'usage' => ['input_tokens' => 1000, 'output_tokens' => 200],
        'model_usage' => ['claude-sonnet-5-5' => ['inputTokens' => 1000, 'outputTokens' => 200, 'cacheReadInputTokens' => 0, 'cacheCreationInputTokens' => 0, 'costUSD' => (float) $cost]],
        'total_cost_usd_estimate' => (float) $cost,
        'num_turns' => 5,
        'session_id' => $session,
    ];
}

/** A completion as the agent service sends it: service token plus the step's own capability JWT (D1). */
function complete(object $t, RunStep $step, array $body, ?string $jwt = null): TestResponse
{
    // Per-request headers, so nothing carries over to the next request in the test.
    return test()->flushHeaders()->postJson("/internal/v1/steps/{$step->id}/complete", $body, [
        'Authorization' => 'Bearer '.config('orbit.service_token'),
        'X-Capability-Token' => $jwt ?? $t->agent->startFor($step->id)->capabilityToken,
    ]);
}

/** @return list<string> event types of the run, in seq order */
function runEventTypes(WorkflowRun $run): array
{
    return asOwner(fn () => Event::query()->where('run_id', $run->id)->orderBy('seq')->get()->map(fn (Event $e): string => $e->type instanceof BackedEnum ? (string) $e->type->value : (string) $e->type)->all());
}

it('runs W2 from discover through the handoff to the approval gate', function (): void {
    $run = w2Run($this);
    expect([$run->status, w2Step($run, 'discover')->status, w2Step($run, 'assess')->status])->toBe(['queued', 'queued', 'pending']);
    Queue::assertPushed(DispatchReadySteps::class);

    // Tick 1: discover starts through the budget gate with a step-bound token and a context pack.
    expect(w2Tick()['started'])->toBe([w2Step($run, 'discover')->id]);
    $discover = w2Step($run, 'discover');
    $start = $this->agent->startFor($discover->id);
    expect([$discover->status, $discover->max_budget_usd, $discover->context_pack_id])->toBe(['running', '4.000000', $start->contextPackId])
        ->and($discover->session_id)->toStartWith('fake-session-')
        ->and($this->agent->starts[0]['key'])->toBe("step:{$discover->id}:start:1")
        ->and([$start->roleKey, $start->model, $start->maxTurns, $start->maxBudgetUsd, $start->deadlineSeconds])->toBe(['researcher', 'claude-sonnet-5-5', 30, 4.0, 900])
        ->and($start->outputSchema['required'])->toBe(['summary_for_next_role', 'output', 'evidence', 'confidence', 'open_questions', 'requests'])
        ->and(asOwner(fn () => WorkflowRun::query()->find($run->id)?->status))->toBe('running');
    $token = asOwner(fn () => CapabilityToken::query()->where('step_id', $discover->id)->sole());
    expect([$token->role_key, $token->client_id, $token->run_id])->toBe(['researcher', $this->client->id, $run->id])
        ->and($token->scopes)->toContain('web:read', 'artifact:write')->not->toContain('approval:request');

    // The session reads its own context pack.
    $this->withToken($start->capabilityToken)->getJson("/internal/v1/context/{$start->contextPackId}")
        ->assertOk()->assertJsonPath('data.content.client.name', 'Hawler Bakery')
        ->assertJsonPath('data.content.untrusted.trigger.window.from', '2027-03-01')
        ->assertJsonPath('data.content.step.key', 'discover');

    // Completion: costs, reservation released, handoff to assess, dispatcher woken.
    (new UniqueLock(app('cache')->store()))->release(new DispatchReadySteps);
    complete($this, $discover, completionBody(discoverOutput(), (string) $discover->session_id))
        ->assertOk()->assertJsonPath('data.status', 'completed');
    Queue::assertPushed(DispatchReadySteps::class, 2);
    asOwner(function () use ($discover, $run): void {
        $done = RunStep::query()->findOrFail($discover->id);
        expect([$done->status, $done->turns, $done->cost_usd, $done->reservation_released_at !== null, $done->output['confidence']])
            ->toBe(['completed', 5, '0.420000', true, 'medium'])
            ->and(CostLedgerEntry::query()->where('step_id', $discover->id)->count())->toBe(1)
            ->and(CapabilityToken::query()->where('step_id', $discover->id)->whereNull('revoked_at')->count())->toBe(0);
        $handoff = Handoff::query()->sole();
        expect([$handoff->from_step_id, $handoff->to_step_id, $handoff->artifact_ids])->toBe([$discover->id, w2Step($run, 'assess')->id, ['019a4b2c-7d20-7a3e-9f00-1c2d3e4f5a60']])
            ->and($handoff->summary)->toStartWith('Newroz (21 March');
    });

    // Tick 2: assess is queued, then started with the handoff and discover's output in its pack.
    $tick = w2Tick();
    $assess = w2Step($run, 'assess');
    expect([$tick['queued'], $tick['started'], $assess->status])->toBe([[$assess->id], [$assess->id], 'running']);
    $pack = asOwner(fn () => ContextPack::query()->where('step_id', $assess->id)->sole());
    expect($pack->content)->not->toHaveKey('handoffs')
        ->and($pack->content['untrusted']['handoffs'][0]['from_step_key'])->toBe('discover')
        ->and($pack->content['untrusted']['handoffs'][0]['summary'])->toStartWith('Newroz (21 March')
        ->and($pack->content['untrusted']['inputs'][0]['output']['occasions'][0]['name'])->toBe('Newroz');

    complete($this, $assess, completionBody(assessOutput(), (string) $assess->session_id, '0.80'))->assertOk();

    // The approval gate holds the run; nothing reports the run as done.
    asOwner(function () use ($run): void {
        $final = WorkflowRun::query()->findOrFail($run->id);
        expect([$final->status, $final->cost_usd])->toBe(['awaiting_approval', '1.220000']);
    });
    expect(runEventTypes($run))->toBe([
        'run.created', 'step.queued', 'step.started', 'step.completed', 'handoff.created',
        'step.queued', 'step.started', 'step.completed', 'step.awaiting_approval', 'approval.requested',
    ]);
    // D3 marker on the step; D2: no session id in any event payload.
    expect(w2Step($run, 'assess')->awaiting_approval_kind)->toBe('brief')
        ->and(asOwner(fn () => Event::query()->get()->contains(fn (Event $e) => array_key_exists('session_id', $e->payload))))->toBeFalse();
});

it('completes a run with run.completed when its last step has no gate', function (): void {
    // A one-step agency-wide definition proves the run-completion path without the approval gate.
    $dir = sys_get_temp_dir().'/orbit-wf-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $definition = json_decode((string) file_get_contents(database_path('workflows/occasion_brief.json')), true);
    $definition['key'] = 'single_step';
    $definition['steps'] = [$definition['steps'][0]];
    file_put_contents("{$dir}/single_step.json", json_encode($definition));
    app(LoadWorkflowDefinitions::class)->handle($dir);

    $run = app(StartWorkflowRun::class)->handle('single_step', $this->client, ['kind' => 'test'], 'single-1');
    w2Tick();
    $step = w2Step($run, 'discover');
    complete($this, $step, completionBody(discoverOutput(), (string) $step->session_id))->assertOk();

    expect(asOwner(fn () => WorkflowRun::query()->find($run->id)?->status))->toBe('completed')
        ->and(runEventTypes($run))->toBe(['run.created', 'step.queued', 'step.started', 'step.completed', 'run.completed']);
});

it('fails the step on invalid output, keeps the costs, and blocks the run for the owner', function (): void {
    $run = w2Run($this);
    w2Tick();
    $discover = w2Step($run, 'discover');
    $bad = discoverOutput();
    $bad['output'] = ['findings' => []]; // the shape of another step, not discover's schema
    $bad['confidence'] = 'certain';

    $response = complete($this, $discover, completionBody($bad, (string) $discover->session_id));
    $response->assertStatus(422)->assertJsonPath('error.code', 'invalid_output');
    expect(array_keys($response->json('error.fields')))->not->toBeEmpty();

    asOwner(function () use ($discover, $run): void {
        $failed = RunStep::query()->findOrFail($discover->id);
        expect([$failed->status, $failed->error['class'], $failed->cost_usd, $failed->reservation_released_at !== null, $failed->output])
            ->toBe(['failed', 'invalid_output', '0.420000', true, null])
            ->and(Blocker::query()->where('step_id', $discover->id)->sole()->reason_code)->toBe('invalid_output')
            ->and(WorkflowRun::query()->findOrFail($run->id)->status)->toBe('blocked')
            ->and(Handoff::query()->count())->toBe(0);
    });

    // A replay of the same completion gives the same answer and records nothing twice.
    complete($this, $discover, completionBody($bad, (string) $discover->session_id))->assertStatus(422)->assertJsonPath('error.code', 'invalid_output');
    expect(asOwner(fn () => CostLedgerEntry::query()->where('step_id', $discover->id)->count()))->toBe(1)
        ->and(runEventTypes($run))->toBe(['run.created', 'step.queued', 'step.started', 'step.failed']);

    // The dependent step never becomes ready.
    w2Tick();
    expect(w2Step($run, 'assess')->status)->toBe('pending');
});

it('accepts only a well-formed completion from the step\'s own session with the service token', function (): void {
    $run = w2Run($this);
    w2Tick();
    $discover = w2Step($run, 'discover');

    // Malformed body: contract violation, no state change.
    $body = completionBody(discoverOutput(), (string) $discover->session_id);
    unset($body['num_turns']);
    complete($this, $discover, $body)->assertStatus(422)->assertJsonPath('error.code', 'invalid_input');
    // Another session.
    complete($this, $discover, completionBody(discoverOutput(), 'some-other-session'))->assertStatus(409)->assertJsonPath('error.code', 'session_mismatch');
    // A capability token, even the step's own, is not the service token.
    $this->flushHeaders()->withToken($this->agent->startFor($discover->id)->capabilityToken)->postJson("/internal/v1/steps/{$discover->id}/complete", completionBody(discoverOutput(), (string) $discover->session_id))
        ->assertUnauthorized();
    // The service token alone is not enough (D1).
    $this->flushHeaders()->withToken((string) config('orbit.service_token'))->postJson("/internal/v1/steps/{$discover->id}/complete", completionBody(discoverOutput(), (string) $discover->session_id))
        ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_token');
    // Another step's JWT.
    $issue = fn (string $stepId): string => app(IssueCapabilityToken::class)->handle(ClientId::fromString($this->client->id), 'researcher', [CapabilityScope::ContextRead], $run->id, $stepId);
    complete($this, $discover, completionBody(discoverOutput(), (string) $discover->session_id), $issue(w2Step($run, 'assess')->id))->assertForbidden()->assertJsonPath('error.code', 'scope');
    // An unknown step.
    $ghost = '019a4b2c-7d20-7a3e-9f00-000000000000';
    $this->flushHeaders()->withToken((string) config('orbit.service_token'))->withHeader('X-Capability-Token', $issue($ghost))
        ->postJson("/internal/v1/steps/{$ghost}/complete", completionBody(discoverOutput(), 'x'))->assertNotFound();
    // Too large: refused before parsing (M6).
    $huge = completionBody(discoverOutput(), (string) $discover->session_id);
    $huge['structured_output']['open_questions'] = [str_repeat('x', 300_000)];
    complete($this, $discover, $huge)->assertStatus(413)->assertJsonPath('error.code', 'payload_too_large');

    expect(w2Step($run, 'discover')->status)->toBe('running')
        ->and(asOwner(fn () => CostLedgerEntry::query()->count()))->toBe(0);

    // A replayed successful completion is answered the same and recorded once.
    complete($this, $discover, completionBody(discoverOutput(), (string) $discover->session_id))->assertOk();
    complete($this, $discover, completionBody(discoverOutput(), (string) $discover->session_id))->assertOk()->assertJsonPath('data.status', 'completed');
    expect(asOwner(fn () => [CostLedgerEntry::query()->count(), Handoff::query()->count(), Event::query()->where('type', 'step.completed')->count()]))->toBe([1, 1, 1]);
});

it('cancels a run: steps cancelled, tokens revoked, agent interrupted, late costs still recorded', function (): void {
    $run = w2Run($this);
    w2Tick();
    $discover = w2Step($run, 'discover');
    $token = $this->agent->startFor($discover->id)->capabilityToken;

    expect(app(CancelRun::class)->handle($run->id, 'system', reason: 'owner stopped it'))->toBeTrue()
        ->and(app(CancelRun::class)->handle($run->id))->toBeFalse();

    asOwner(function () use ($run, $discover): void {
        expect(WorkflowRun::query()->findOrFail($run->id)->status)->toBe('cancelled')
            ->and(RunStep::query()->where('run_id', $run->id)->pluck('status')->sort()->values()->all())->toBe(['cancelled', 'cancelled'])
            ->and(CapabilityToken::query()->where('run_id', $run->id)->whereNull('revoked_at')->count())->toBe(0)
            ->and(Event::query()->where('type', 'run.cancelled')->sole()->payload['interrupted_step_ids'])->toBe([$discover->id]);
    });
    Queue::assertPushed(InterruptAgentStep::class, fn (InterruptAgentStep $job) => $job->stepId === $discover->id);
    app()->call([new InterruptAgentStep($discover->id, 1), 'handle']);
    expect($this->agent->interrupts)->toBe([['step_id' => $discover->id, 'key' => "step:{$discover->id}:interrupt:1"]]);

    // The revoked token stops the session; a late completion is refused as a result but its spend is
    // recorded and the reservation released (rule 7).
    $this->withToken($token)->postJson("/internal/v1/steps/{$discover->id}/heartbeat")->assertUnauthorized();
    complete($this, $discover, completionBody(discoverOutput(), (string) $discover->session_id))->assertStatus(409)->assertJsonPath('error.code', 'step_not_running');
    asOwner(function () use ($discover): void {
        $step = RunStep::query()->findOrFail($discover->id);
        expect([$step->status, $step->cost_usd, $step->reservation_released_at !== null])->toBe(['cancelled', '0.420000', true]);
    });

    // Nothing of a cancelled run starts again.
    expect(w2Tick()['started'])->toBe([]);
});

it('recovers a step whose heartbeat went stale and finishes the run on the new attempt', function (): void {
    $run = w2Run($this);
    w2Tick();
    $lost = w2Step($run, 'discover');
    $lostToken = $this->agent->startFor($lost->id)->capabilityToken;

    // The agent dies: no heartbeat for more than 120 s.
    $result = app(RecoverInterruptedRuns::class)->handle(CarbonImmutable::now()->addMinutes(3));
    $retry = w2Step($run, 'discover');
    expect($result['recovered'])->toBe([$retry->id])
        ->and([$retry->attempt, $retry->status])->toBe([2, 'queued'])
        ->and(asOwner(fn () => RunStep::query()->find($lost->id)?->status))->toBe('interrupted');
    $this->withToken($lostToken)->postJson("/internal/v1/steps/{$lost->id}/heartbeat")->assertUnauthorized();

    // The dispatcher starts the new attempt with a new session, token and context pack.
    expect(w2Tick()['started'])->toBe([$retry->id]);
    $retry = w2Step($run, 'discover');
    expect($retry->session_id)->not->toBe($lost->session_id)->toStartWith('fake-session-')
        ->and($retry->context_pack_id)->not->toBe($lost->context_pack_id);

    complete($this, $retry, completionBody(discoverOutput(), (string) $retry->session_id))->assertOk();
    expect(asOwner(fn () => Handoff::query()->sole()->from_step_id))->toBe($retry->id);

    // The lost attempt's 4.00 USD reservation still counts (unknown spend): 0.42 + 4.00 + 3.00 fits 8.00.
    w2Tick();
    $assess = w2Step($run, 'assess');
    expect($assess->status)->toBe('running');
    complete($this, $assess, completionBody(assessOutput(), (string) $assess->session_id))->assertOk();

    expect(asOwner(fn () => WorkflowRun::query()->find($run->id)?->status))->toBe('awaiting_approval')
        ->and(runEventTypes($run))->toBe([
            'run.created', 'step.queued', 'step.started', 'step.recovered', 'step.started', 'step.completed', 'handoff.created',
            'step.queued', 'step.started', 'step.completed', 'step.awaiting_approval', 'approval.requested',
        ]);
});

it('blocks the next step for budget while a lost attempt\'s reservation leaves no room', function (): void {
    $run = w2Run($this);
    w2Tick();
    app(RecoverInterruptedRuns::class)->handle(CarbonImmutable::now()->addMinutes(3));
    w2Tick();
    $retry = w2Step($run, 'discover');
    complete($this, $retry, completionBody(discoverOutput(), (string) $retry->session_id, '1.50'))->assertOk();

    // 1.50 spent + 4.00 held by the lost attempt + 3.00 for assess > 8.00: blocked, never started.
    w2Tick();
    $assess = w2Step($run, 'assess');
    expect([$assess->status, $assess->max_budget_usd])->toBe(['blocked', null])
        ->and(asOwner(fn () => Blocker::query()->where('step_id', $assess->id)->sole()->reason_code))->toBe('budget')
        ->and(asOwner(fn () => WorkflowRun::query()->find($run->id)?->status))->toBe('blocked')
        ->and($this->agent->starts)->toHaveCount(2);
});

it('starts the dependent step once the lost attempt reports its costs', function (): void {
    $run = w2Run($this);
    w2Tick();
    $lost = w2Step($run, 'discover');
    app(RecoverInterruptedRuns::class)->handle(CarbonImmutable::now()->addMinutes(3));

    // The lost session finished after all: its spend is now known and its reservation released.
    complete($this, $lost, completionBody(discoverOutput(), (string) $lost->session_id, '0.30'))->assertStatus(409)->assertJsonPath('error.code', 'step_not_running');

    w2Tick();
    $retry = w2Step($run, 'discover');
    complete($this, $retry, completionBody(discoverOutput(), (string) $retry->session_id, '1.50'))->assertOk();
    w2Tick();

    // 0.30 + 1.50 + 3.00 fits once the lost attempt's reservation is released.
    expect(w2Step($run, 'assess')->status)->toBe('running')
        ->and(asOwner(fn () => WorkflowRun::query()->find($run->id)?->cost_usd))->toBe('1.800000');
});

it('creates a run once per idempotency key and starts each step once per tick', function (): void {
    $first = w2Run($this, 'same-key');
    $again = w2Run($this, 'same-key');
    expect($again->id)->toBe($first->id)
        ->and(asOwner(fn () => [WorkflowRun::query()->count(), RunStep::query()->count(), Event::query()->where('type', 'run.created')->count()]))->toBe([1, 2, 1]);

    w2Tick();
    w2Tick();
    expect($this->agent->starts)->toHaveCount(1)
        ->and(asOwner(fn () => Event::query()->where('type', 'step.started')->count()))->toBe(1);
});

it('refuses a client-scoped workflow without a client', function (): void {
    app(StartWorkflowRun::class)->handle('occasion_brief', null, [], 'no-client');
})->throws(InvalidArgumentException::class, 'needs a client');
