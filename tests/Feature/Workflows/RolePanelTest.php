<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Events\Application\ConsumeAgentEvents;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\RoleScopes;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\AskRole;
use App\Modules\Workflows\Application\CancelRun;
use App\Modules\Workflows\Application\GetRolePanel;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Application\StopRun;
use App\Modules\Workflows\Domain\AgentService\AgentReadiness;
use App\Modules\Workflows\Domain\InvalidWorkflowDefinition;
use App\Modules\Workflows\Domain\RoleCatalog;
use App\Modules\Workflows\Domain\RunNotStoppable;
use App\Modules\Workflows\Domain\StepDefinition;
use App\Modules\Workflows\Domain\StepNotInPanel;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\ContextPack;
use App\Modules\Workflows\Infrastructure\InterruptAgentStep;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\StoredWorkflowDefinition;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * p1.agent_panel backend: GET /api/v1/roles/{key} tabs over rows the real engine wrote, client
 * isolation, permissions, and "Ask this role" through StartWorkflowRun and the dispatcher.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    app(LoadWorkflowDefinitions::class)->handleAll();
    $this->clientA = makeClient('Hawler Bakery');
    $this->clientB = makeClient('Duhok Motors');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
});

function rpRun(Client $client, ?string $key = null): WorkflowRun
{
    return app(StartWorkflowRun::class)->handle('occasion_brief', $client, ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], $key ?? (string) Str::uuid7(), 'system');
}

function rpTick(): array
{
    return app(StartReadySteps::class)->handle();
}

function rpStep(WorkflowRun|string $run, string $key): RunStep
{
    $runId = $run instanceof WorkflowRun ? $run->id : $run;

    return asOwner(fn () => RunStep::query()->where('run_id', $runId)->where('key', $key)->orderByDesc('attempt')->firstOrFail());
}

/** @param array<string, mixed> $output the envelope's `output` */
function rpEnvelope(array $output, string $summary): array
{
    return ['summary_for_next_role' => $summary, 'output' => $output, 'evidence' => [], 'confidence' => 'medium', 'open_questions' => [], 'requests' => []];
}

function rpDiscoverOutput(string $relevance = 'The biggest seasonal moment for a Erbil bakery.', int $count = 1): array
{
    return [
        'window' => ['from' => '2027-03-01', 'to' => '2027-05-31'],
        'occasions' => array_fill(0, $count, [
            'name' => 'Newroz', 'occasion_id' => null, 'date' => '2027-03-21', 'tier' => 'krg', 'status' => 'approved',
            'requires_announcement' => false, 'relevance' => $relevance,
            'sources' => [['url' => 'https://gov.krd/english/news/newroz', 'fetched_at' => '2027-02-01T10:00:00Z', 'source_id' => null]],
        ]),
        'memo_artifact_id' => null, 'coverage' => ['registry' => 'empty', 'web_search' => 'not_configured', 'web_fetch' => 'used'],
    ];
}

function rpAssessOutput(): array
{
    return [
        'recommendations' => [[
            'occasion' => 'Newroz', 'date' => '2027-03-21', 'angle' => 'Kulicha for the family table', 'rationale' => 'Approved date.',
            'formats' => ['carousel'], 'lead_time_days' => 14, 'risks' => [], 'occasion_id' => null, 'source_ids' => [],
        ]],
        'not_recommended' => [],
        'strategy_artifact_id' => null,
    ];
}

/** The agent service's completion report: service token plus the step's own capability JWT. */
function rpComplete(object $t, RunStep $step, array $envelope, string $cost = '0.42', string $model = 'claude-sonnet-5-5'): TestResponse
{
    return test()->flushHeaders()->postJson("/internal/v1/steps/{$step->id}/complete", [
        'structured_output' => $envelope,
        'usage' => ['input_tokens' => 1000, 'output_tokens' => 200],
        'model_usage' => [$model => ['inputTokens' => 1000, 'outputTokens' => 200, 'cacheReadInputTokens' => 0, 'cacheCreationInputTokens' => 0, 'costUSD' => (float) $cost]],
        'total_cost_usd_estimate' => (float) $cost,
        'num_turns' => 3,
        'session_id' => $step->session_id,
    ], [
        'Authorization' => 'Bearer '.config('orbit.service_token'),
        'X-Capability-Token' => $t->agent->startFor($step->id)->capabilityToken,
    ])->assertOk();
}

/** A PostToolUse entry through the event consumer's trust checks, as the agent service writes it. */
function rpTool(RunStep $step, string $tool, bool $ok = true): Event
{
    return app(ConsumeAgentEvents::class)->recordEntry(['event' => json_encode([
        'id' => (string) Str::uuid(),
        'type' => EventType::ToolInvoked->value,
        'occurred_at' => CarbonImmutable::now()->toIso8601ZuluString('microsecond'),
        'run_id' => $step->run_id,
        'step_id' => $step->id,
        'session_id' => $step->session_id,
        'actor' => "role:{$step->role_key}",
        'summary' => "Tool {$tool}",
        'payload' => ['tool' => $tool, 'ok' => $ok, 'duration_ms' => 120],
        'source' => EventSource::AgentSdkHook->value,
    ], JSON_THROW_ON_ERROR)]);
}

function rpPanel(User $user, string $role, array $query = []): TestResponse
{
    return test()->actingAs($user)->getJson("/api/v1/roles/{$role}?".http_build_query($query));
}

function rpAsk(User $user, string $role, array $body, ?string $key = 'ask-1'): TestResponse
{
    return test()->actingAs($user)->postJson("/api/v1/roles/{$role}/ask", $body, $key === null ? [] : ['Idempotency-Key' => $key]);
}

/** A W2 run of client A taken through discover → handoff → assess → approval gate by the engine. */
function rpFinishedRun(object $t, Client $client, string $cost = '0.42'): WorkflowRun
{
    $run = rpRun($client);
    rpTick();
    $discover = rpStep($run, 'discover');
    rpTool($discover, 'mcp__orbit__web_fetch');
    rpComplete($t, $discover, rpEnvelope(rpDiscoverOutput(), "Newroz for {$client->name}"), $cost);
    rpTick();
    rpComplete($t, rpStep($run, 'assess'), rpEnvelope(rpAssessOutput(), 'Recommend a Newroz carousel.'), '0.30', 'claude-opus-5-5');

    return $run;
}

it('shows the now tab from running, pending and blocked steps with the last tool and the open blocker', function (): void {
    $run = rpRun($this->clientA);
    rpTick();
    $discover = rpStep($run, 'discover');
    rpTool($discover, 'mcp__orbit__knowledge_search');
    $tool = rpTool($discover, 'mcp__orbit__web_fetch', ok: false);

    // A second client's step is blocked in test mode (no Anthropic key).
    $this->agent->readiness = AgentReadiness::TestMode;
    $blockedRun = rpRun($this->clientB);
    rpTick();

    $res = rpPanel($this->owner, 'researcher', ['tab' => 'now'])->assertOk();
    expect($res->json('data.role'))->toMatchArray(['key' => 'researcher', 'name' => 'Researcher', 'department' => 'Research & Strategy', 'model' => 'claude-sonnet-5-5', 'state' => 'working'])
        ->and($res->json('data.role.since_seq'))->toBe(asOwner(fn () => (int) Event::query()->whereIn('step_id', [$discover->id, rpStep($blockedRun, 'discover')->id])->max('seq')))
        ->and($res->json('data.role.ask'))->toBe(['available' => true, 'reason_code' => null, 'reason' => null, 'test_mode' => true, 'agent' => 'test_mode'])
        ->and($res->json('data.tab'))->toBe('now');

    $steps = collect($res->json('data.data.steps'))->keyBy('run_id');
    expect($steps)->toHaveCount(2);
    $running = $steps[$run->id];
    expect($running)->toMatchArray([
        'step_id' => $discover->id, 'client_id' => $this->clientA->id, 'client_name' => 'Hawler Bakery', 'definition_key' => 'occasion_brief',
        'step_key' => 'discover', 'status' => 'running', 'attempt' => 1, 'blocker' => null, 'awaiting_approval_kind' => null,
    ])->and($running['last_tool'])->toBe(['tool' => 'mcp__orbit__web_fetch', 'ok' => false, 'at' => $tool->occurred_at->utc()->toIso8601ZuluString('microsecond')])
        ->and($running['started_at'])->not->toBeNull();

    $blocked = $steps[$blockedRun->id];
    expect([$blocked['status'], $blocked['last_tool'], $blocked['blocker']['reason_code'], $blocked['blocker']['detail']['test_mode']])->toBe(['blocked', null, 'policy', true]);

    // The strategist's assess step waits on its input: listed as pending, and the role is idle.
    $strategist = rpPanel($this->owner, 'strategist')->assertOk();
    expect($strategist->json('data.tab'))->toBe('now')
        ->and($strategist->json('data.role.state'))->toBe('idle')
        ->and(collect($strategist->json('data.data.steps'))->pluck('status')->all())->toBe(['pending', 'pending']);

    // A role with nothing returns empty lists, never placeholders.
    expect(rpPanel($this->owner, 'writer')->assertOk()->json('data'))->toMatchArray(['tab' => 'now', 'data' => ['steps' => []]])
        ->and(rpPanel($this->owner, 'writer')->json('data.role.state'))->toBe('idle');
});

it('shows a starting step as queued, as the office does', function (): void {
    $run = rpRun($this->clientA);
    $step = rpStep($run, 'discover');
    asOwner(fn () => $step->update(['status' => 'running', 'start_count' => 1, 'start_attempts' => 1, 'started_at' => now()]));

    $res = rpPanel($this->owner, 'researcher')->assertOk();
    expect($res->json('data.data.steps.0.status'))->toBe('queued')->and($res->json('data.role.state'))->toBe('queued');
});

it('shows history, outputs, interactions and cost from a run the engine finished', function (): void {
    $run = rpFinishedRun($this, $this->clientA);
    $discover = rpStep($run, 'discover');
    $assess = rpStep($run, 'assess');

    $history = rpPanel($this->owner, 'researcher', ['tab' => 'history'])->assertOk();
    expect($history->json('data.data.steps'))->toHaveCount(1);
    $row = $history->json('data.data.steps.0');
    expect($row)->toMatchArray(['step_id' => $discover->id, 'run_id' => $run->id, 'client_name' => 'Hawler Bakery', 'definition_key' => 'occasion_brief', 'step_key' => 'discover', 'status' => 'completed', 'attempt' => 1])
        ->and($row['ended_at'])->not->toBeNull()
        ->and($row['duration_s'])->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($history->json('data.data.next_before'))->toBeNull()
        ->and($history->json('data.role.state'))->toBe('idle');

    $outputs = rpPanel($this->owner, 'researcher', ['tab' => 'outputs'])->assertOk();
    expect($outputs->json('data.data.outputs'))->toHaveCount(1)
        ->and($outputs->json('data.data.outputs.0'))->toMatchArray(['step_id' => $discover->id, 'run_id' => $run->id, 'client_name' => 'Hawler Bakery', 'step_key' => 'discover', 'summary_for_next_role' => 'Newroz for Hawler Bakery', 'truncated' => false])
        ->and($outputs->json('data.data.outputs.0.output'))->toEqual(rpDiscoverOutput())
        ->and($outputs->json('data.data.outputs.0.completed_at'))->not->toBeNull();

    $out = rpPanel($this->owner, 'researcher', ['tab' => 'interactions'])->assertOk();
    expect($out->json('data.data.handoffs'))->toHaveCount(1)
        ->and($out->json('data.data.handoffs.0'))->toMatchArray(['direction' => 'out', 'other_role' => 'strategist', 'step_id' => $discover->id, 'run_id' => $run->id, 'summary' => 'Newroz for Hawler Bakery'])
        ->and($out->json('data.data.consultations'))->toBe([]);
    expect($out->json('data.data.handoffs.0'))->toMatchArray(['client_id' => $this->clientA->id, 'client_name' => 'Hawler Bakery', 'from_step_key' => 'discover', 'to_step_key' => 'assess']);
    $in = rpPanel($this->owner, 'strategist', ['tab' => 'interactions'])->assertOk();
    expect($in->json('data.data.handoffs.0'))->toMatchArray(['id' => $out->json('data.data.handoffs.0.id'), 'direction' => 'in', 'other_role' => 'researcher', 'step_id' => $assess->id]);

    $cost = rpPanel($this->owner, 'researcher', ['tab' => 'cost'])->assertOk();
    expect($cost->json('data.data'))->toMatchArray(['estimate' => true, 'month_usd' => '0.420000', 'today_usd' => '0.420000', 'by_model' => ['claude-sonnet-5-5' => '0.420000']])
        ->and($cost->json('data.data.recent'))->toHaveCount(1)
        ->and($cost->json('data.data.recent.0'))->toMatchArray(['step_id' => $discover->id, 'model' => 'claude-sonnet-5-5', 'usd_estimate' => '0.420000']);
    expect(rpPanel($this->owner, 'strategist', ['tab' => 'cost'])->json('data.data.by_model'))->toBe(['claude-opus-5-5' => '0.300000']);

    // The assess step owes the brief approval: it stays in the strategist's now tab.
    $now = rpPanel($this->owner, 'strategist')->assertOk();
    expect($now->json('data.data.steps'))->toHaveCount(1)
        ->and($now->json('data.data.steps.0'))->toMatchArray(['step_id' => $assess->id, 'status' => 'completed', 'awaiting_approval_kind' => 'brief']);

    // An empty cost tab keeps by_model an object.
    expect(rpPanel($this->owner, 'writer', ['tab' => 'cost'])->assertOk()->getContent())->toContain('"by_model":{}');
});

it('counts cost in the agency timezone: today and month boundaries', function (): void {
    rpFinishedRun($this, $this->clientA);
    $panel = app(GetRolePanel::class);
    $role = RoleCatalog::find('researcher');
    $ask = ['available' => true, 'reason' => null];

    $tomorrow = asOwner(fn () => $panel->handle($role, $ask, 'cost', null, false, now: CarbonImmutable::now()->addDay()));
    $nextMonth = asOwner(fn () => $panel->handle($role, $ask, 'cost', null, false, now: CarbonImmutable::now()->addMonthsNoOverflow(1)->startOfMonth()->addDays(2)));
    expect($tomorrow['data']['today_usd'])->toBe('0.000000')
        ->and($nextMonth['data']['month_usd'])->toBe('0.000000')
        ->and($nextMonth['data']['recent'])->toHaveCount(1);
});

it('never shows another client\'s steps, outputs or costs to a scope on client A', function (): void {
    $runA = rpFinishedRun($this, $this->clientA, '0.42');
    $runB = rpFinishedRun($this, $this->clientB, '0.77');
    $this->agent->readiness = AgentReadiness::TestMode;
    rpRun($this->clientB); // a blocked step of B for the now tab
    $tabs = ['now', 'history', 'outputs', 'interactions', 'cost'];

    // The owner focused on client A, through the API.
    foreach (['researcher', 'strategist'] as $role) {
        foreach ($tabs as $tab) {
            $body = rpPanel($this->owner, $role, ['tab' => $tab, 'client' => $this->clientA->id])->assertOk()->getContent();
            expect($body)->not->toContain($runB->id)->not->toContain($this->clientB->id)->not->toContain('Duhok')->not->toContain('0.770000');
        }
    }
    expect(rpPanel($this->owner, 'researcher', ['tab' => 'outputs', 'client' => $this->clientA->id])->json('data.data.outputs.0.run_id'))->toBe($runA->id);

    // A client scope (what a client viewer's request runs under), no focus: RLS alone hides B.
    $panel = app(GetRolePanel::class);
    $scope = app(DatabaseScope::class);
    foreach ($tabs as $tab) {
        $data = $scope->runAsClient(ClientId::fromString($this->clientA->id), fn () => $panel->handle(RoleCatalog::find('researcher'), ['available' => false, 'reason' => 'x'], $tab, null, false));
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        expect($json)->not->toContain($runB->id)->not->toContain('Duhok')->not->toContain('0.770000');
    }
    $cost = $scope->runAsClient(ClientId::fromString($this->clientA->id), fn () => $panel->handle(RoleCatalog::find('researcher'), ['available' => false, 'reason' => 'x'], 'cost', null, false));
    expect($cost['data']['month_usd'])->toBe('0.420000');

    // Under a client scope the history cursor cannot point at B's step either.
    expect(fn () => $scope->runAsClient(ClientId::fromString($this->clientA->id), fn () => $panel->handle(RoleCatalog::find('researcher'), ['available' => false, 'reason' => 'x'], 'history', null, false, before: rpStep($runB, 'discover')->id)))
        ->toThrow(InvalidArgumentException::class);

    // An unknown or invisible client focus is not found.
    rpPanel($this->owner, 'researcher', ['client' => (string) Str::uuid()])->assertNotFound()->assertJsonPath('error.code', 'not_found');
});

it('answers 404 for an unknown role', function (): void {
    rpPanel($this->owner, 'janitor')->assertNotFound()->assertJsonPath('error.code', 'not_found');
    rpPanel($this->owner, 'Not-A-Key')->assertNotFound();
    rpAsk($this->owner, 'janitor', ['question' => 'Hi?', 'client_id' => $this->clientA->id])->assertNotFound();
});

it('refuses roles without the permissions', function (): void {
    foreach ([Role::ClientViewer, Role::Videographer, Role::Editor] as $rbac) {
        $user = asOwner(fn () => User::factory()->role($rbac)->create());
        rpPanel($user, 'researcher')->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        rpAsk($user, 'researcher', ['question' => 'Hi?', 'client_id' => $this->clientA->id])->assertForbidden();
    }
    // A producer views the panel but cannot ask: asking starts paid AI work (control-ai).
    $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
    rpPanel($producer, 'researcher')->assertOk();
    rpAsk($producer, 'researcher', ['question' => 'Hi?', 'client_id' => $this->clientA->id])->assertForbidden();
    expect(asOwner(fn () => WorkflowRun::query()->count()))->toBe(0);

    test()->flushSession();
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/roles/researcher')->assertUnauthorized();
});

it('validates tab, limit, client and before', function (): void {
    rpPanel($this->owner, 'researcher', ['tab' => 'secrets'])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_input');
    rpPanel($this->owner, 'researcher', ['limit' => 101])->assertUnprocessable();
    rpPanel($this->owner, 'researcher', ['limit' => 0])->assertUnprocessable();
    rpPanel($this->owner, 'researcher', ['client' => 'nope'])->assertUnprocessable();
    rpPanel($this->owner, 'researcher', ['tab' => 'history', 'before' => (string) Str::uuid()])->assertUnprocessable()->assertJsonPath('error.fields.before.0', 'The before cursor is not a step in this history.');
});

it('pages history newest first with the before cursor', function (): void {
    $runs = [];
    foreach (range(1, 5) as $i) {
        $runs[] = $run = rpRun($this->clientA, "cursor-{$i}");
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
        app(CancelRun::class)->handle($run->id);
    }
    CarbonImmutable::setTestNow();
    $expected = array_map(fn (WorkflowRun $r): string => rpStep($r, 'discover')->id, array_reverse($runs));

    $seen = [];
    $before = null;
    $pages = 0;
    do {
        $res = rpPanel($this->owner, 'researcher', array_filter(['tab' => 'history', 'limit' => 2, 'before' => $before]))->assertOk();
        $ids = array_column($res->json('data.data.steps'), 'step_id');
        expect(count($ids))->toBeLessThanOrEqual(2)
            ->and(array_column($res->json('data.data.steps'), 'status'))->each->toBe('cancelled');
        $seen = [...$seen, ...$ids];
        $before = $res->json('data.data.next_before');
        $pages++;
    } while ($before !== null && $pages < 10);

    expect($pages)->toBe(3)->and($seen)->toBe($expected);
});

it('cuts an output over 20 KB to a UTF-8 string and marks it truncated', function (): void {
    $run = rpRun($this->clientA);
    rpTick();
    $discover = rpStep($run, 'discover');
    // 30 occasions of 1,000 Kurdish characters (two bytes each): about 60 KB of JSON.
    $big = rpDiscoverOutput(str_repeat('ک', 1000), 30);
    rpComplete($this, $discover, rpEnvelope($big, 'Thirty occasions.'));

    $output = rpPanel($this->owner, 'researcher', ['tab' => 'outputs'])->assertOk()->json('data.data.outputs.0');
    expect($output['truncated'])->toBeTrue()
        ->and($output['output'])->toBeString()
        ->and(strlen($output['output']))->toBeLessThanOrEqual(GetRolePanel::OUTPUT_MAX_BYTES)->toBeGreaterThan(GetRolePanel::OUTPUT_MAX_BYTES - 4)
        ->and(mb_check_encoding($output['output'], 'UTF-8'))->toBeTrue()
        ->and($output['output'])->toStartWith('{')
        ->and($output['summary_for_next_role'])->toBe('Thirty occasions.');
});

it('leaves out testing_* runs unless the office test endpoint is enabled', function (): void {
    asOwner(fn () => app(LoadWorkflowDefinitions::class)->handle(database_path('workflows/testing')));
    $run = app(StartWorkflowRun::class)->handleTesting('testing_office', $this->clientA, ['kind' => 'office_test'], 'office-e2e-1', 'system');

    expect(rpPanel($this->owner, 'researcher')->json('data.data.steps'))->toBe([]);

    config(['orbit.testing_endpoints' => true]);
    expect(array_column(rpPanel($this->owner, 'researcher')->json('data.data.steps'), 'run_id'))->toBe([$run->id]);
});

it('asks a role: one run of ask_{role}, idempotent per key, question in the untrusted context', function (): void {
    $body = ['question' => 'Which occasions in March fit this bakery?', 'client_id' => $this->clientA->id];
    $first = rpAsk($this->owner, 'researcher', $body, 'ask-k1')->assertCreated();
    $again = rpAsk($this->owner, 'researcher', $body, 'ask-k1')->assertCreated();

    expect($again->json('data'))->toBe($first->json('data'))
        ->and(asOwner(fn () => WorkflowRun::query()->count()))->toBe(1)
        ->and(asOwner(fn () => RunStep::query()->count()))->toBe(1);
    $run = asOwner(fn () => WorkflowRun::query()->sole());
    $step = rpStep($run, 'answer');
    expect([$run->id, $step->id])->toBe([$first->json('data.run_id'), $first->json('data.step_id')])
        ->and([$run->definition_key, $run->client_id, $run->created_by, $run->budget_usd, $step->role_key, $step->status])
        ->toBe(['ask_researcher', $this->clientA->id, $this->owner->id, '0.5000', 'researcher', 'queued'])
        ->and($run->trigger)->toEqual(['kind' => 'ask', 'by' => "user:{$this->owner->id}", 'role' => 'researcher', 'question' => $body['question']]);

    // Same key, different question: refused, nothing new.
    rpAsk($this->owner, 'researcher', ['question' => 'Something else?'] + $body, 'ask-k1')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    expect(asOwner(fn () => WorkflowRun::query()->count()))->toBe(1);

    // The dispatcher starts it like any step: the definition's limits, the question as untrusted data.
    expect(rpTick()['started'])->toBe([$step->id]);
    $start = $this->agent->startFor($step->id);
    expect([$start->roleKey, $start->model, $start->maxTurns, $start->maxBudgetUsd])->toBe(['researcher', 'claude-sonnet-5-5', 3, 0.5])
        ->and(array_keys($start->outputSchema['properties']['output']['properties']))->toBe(['answer', 'sources', 'confidence']);
    $pack = asOwner(fn () => ContextPack::query()->findOrFail($start->contextPackId));
    expect($pack->content['untrusted']['trigger']['question'])->toBe($body['question'])
        ->and($pack->content['untrusted']['notice'])->not->toBeEmpty()
        ->and(json_encode($pack->content['step'], JSON_THROW_ON_ERROR))->not->toContain('March fit');

    // The answer, once the session reports it, is the step's structured output in the outputs tab.
    $answer = ['answer' => 'Newroz on 21 March.', 'sources' => [['kind' => 'url', 'ref' => 'https://gov.krd/english/news/newroz', 'fetched_at' => '2027-02-01T10:00:00Z']], 'confidence' => 'medium'];
    rpComplete($this, rpStep($run, 'answer'), rpEnvelope($answer, 'Newroz on 21 March.'), '0.05');
    $outputs = rpPanel($this->owner, 'researcher', ['tab' => 'outputs'])->assertOk();
    expect($outputs->json('data.data.outputs.0.output'))->toEqual($answer)
        ->and(asOwner(fn () => WorkflowRun::query()->sole()->status))->toBe('completed');
});

it('validates the ask request', function (): void {
    rpAsk($this->owner, 'researcher', ['question' => 'Hi?', 'client_id' => $this->clientA->id], null)->assertUnprocessable()->assertJsonPath('error.fields.idempotency_key.0', 'An Idempotency-Key header of 1 to 255 characters is required.');
    rpAsk($this->owner, 'researcher', ['question' => 'Hi?', 'client_id' => $this->clientA->id], str_repeat('k', 256))->assertUnprocessable();
    rpAsk($this->owner, 'researcher', ['question' => str_repeat('x', AskRole::QUESTION_MAX + 1), 'client_id' => $this->clientA->id])->assertUnprocessable();
    rpAsk($this->owner, 'researcher', ['question' => '', 'client_id' => $this->clientA->id])->assertUnprocessable();
    rpAsk($this->owner, 'researcher', ['question' => 'Hi?'])->assertUnprocessable();
    rpAsk($this->owner, 'researcher', ['question' => 'Hi?', 'client_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonPath('error.fields.client_id.0', 'No such client.');
    expect(asOwner(fn () => WorkflowRun::query()->count()))->toBe(0);
});

it('refuses to ask while the role\'s ask definition is missing', function (): void {
    // The file exists but its row is gone (never loaded); an inactive version counts as missing too.
    asOwner(fn () => StoredWorkflowDefinition::query()->where('key', 'ask_writer')->delete());
    asOwner(fn () => StoredWorkflowDefinition::query()->where('key', 'ask_reviewer')->update(['active' => false]));
    rpAsk($this->owner, 'reviewer', ['question' => 'Check this?', 'client_id' => $this->clientA->id], 'ask-r')->assertStatus(409)->assertJsonPath('error.code', 'ask_unavailable');

    rpAsk($this->owner, 'writer', ['question' => 'Draft a caption?', 'client_id' => $this->clientA->id])->assertStatus(409)->assertJsonPath('error.code', 'ask_unavailable');
    expect(rpPanel($this->owner, 'writer')->json('data.role.ask'))->toMatchArray(['available' => false]);

    // The Director and Template Studio have no ask definition by design.
    rpAsk($this->owner, 'director', ['question' => 'Status?', 'client_id' => $this->clientA->id])->assertStatus(409)->assertJsonPath('error.code', 'ask_unavailable');
    rpAsk($this->owner, 'template_studio', ['question' => 'Status?', 'client_id' => $this->clientA->id])->assertStatus(409);
    expect(rpPanel($this->owner, 'director')->json('data.role.ask.reason'))->toContain('Director chat');
    expect(asOwner(fn () => WorkflowRun::query()->count()))->toBe(0);
});

it('blocks an ask in test mode without an Anthropic key and never shows an answer', function (): void {
    $this->agent->readiness = AgentReadiness::TestMode;
    $res = rpAsk($this->owner, 'strategist', ['question' => 'Is Newroz worth a carousel?', 'client_id' => $this->clientA->id])->assertCreated();

    rpTick();

    $step = rpStep($res->json('data.run_id'), 'answer');
    $blocker = asOwner(fn () => Blocker::query()->where('step_id', $step->id)->sole());
    expect([$step->status, $blocker->reason_code, $blocker->detail['test_mode']])->toBe(['blocked', 'policy', true])
        ->and($this->agent->starts)->toBe([])
        ->and(rpPanel($this->owner, 'strategist', ['tab' => 'outputs'])->json('data.data.outputs'))->toBe([]);
    $now = rpPanel($this->owner, 'strategist')->assertOk();
    expect($now->json('data.role.state'))->toBe('blocked')
        ->and($now->json('data.data.steps.0'))->toMatchArray(['step_id' => $step->id, 'definition_key' => 'ask_strategist', 'status' => 'blocked'])
        ->and($now->json('data.data.steps.0.blocker.detail.test_mode'))->toBeTrue();
});

it('loads one valid ask definition per Claude role, matching the role catalog', function (): void {
    $definitions = app(WorkflowDefinitions::class);
    $expected = array_values(array_filter(array_keys(RoleCatalog::models()), fn (string $k): bool => RoleCatalog::askExcluded($k) === null));
    expect(count($expected))->toBe(10);
    foreach ($expected as $role) {
        $definition = asOwner(fn (): WorkflowDefinition => $definitions->latestActive("ask_{$role}"));
        $step = $definition->steps[0];
        expect(count($definition->steps))->toBe(1)
            ->and([$definition->requiresClient, (string) $definition->budgetUsd, $step->role, $step->model, $step->maxTurns, (string) $step->maxBudgetUsd, $step->inputFrom, $step->gate])
            ->toBe([true, '0.500000', $role, RoleCatalog::models()[$role], 3, '0.500000', [], 'none'])
            ->and($step->outputSchema['required'])->toBe(['answer', 'sources', 'confidence'])
            ->and($step->scopes)->not->toBeNull();
    }
    // The root loader alone does not load them; orbit:workflows:load (handleAll) does, idempotently.
    expect(app(LoadWorkflowDefinitions::class)->handleAll()['loaded'])->toBe([]);
});

/** A copy of an ask definition with its step changed, in a fresh temporary directory. */
function rpAskDefinitionDir(string $role, array $stepChanges): string
{
    $definition = json_decode((string) file_get_contents(database_path("workflows/ask/ask_{$role}.json")), true);
    $definition['version'] = 99;
    $definition['steps'][0] = array_merge($definition['steps'][0], $stepChanges);
    $dir = sys_get_temp_dir().'/orbit-ask-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("{$dir}/ask_{$role}.json", json_encode($definition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

    return $dir;
}

it('issues an ask step a read-only token, while other steps keep the role\'s row', function (): void {
    config(['orbit.max_concurrent_steps' => 10]); // five steps run at once here
    $writes = ['knowledge:propose', 'artifact:write', 'approval:request', 'consult:ask', 'production:write', 'publish:schedule', 'ads:propose', 'image:generate', 'render:use', 'qa:run', 'template:request', 'run:create', 'run:stop', 'approval:record', 'ops:control'];
    $read = ['context:read', 'graph:read', 'knowledge:read', 'artifact:read'];
    $expected = ['researcher' => [...$read, 'web:read'], 'ads_analyst' => [...$read, 'ads:read'], 'producer' => $read, 'designer' => $read];

    foreach ($expected as $role => $scopes) {
        $res = rpAsk($this->owner, $role, ['question' => "What do you know, {$role}?", 'client_id' => $this->clientA->id], "scopes-{$role}")->assertCreated();
        rpTick();
        $stepId = $res->json('data.step_id');
        $token = asOwner(fn () => CapabilityToken::query()->where('step_id', $stepId)->sole());
        // The signed claims match the row (validation rejects any difference), so the row is the token.
        expect($token->scopes)->toEqualCanonicalizing($scopes)
            ->and(array_intersect($token->scopes, $writes))->toBe([]);
        $claims = (array) JWT::decode($this->agent->startFor($stepId)->capabilityToken, new Key((string) config('orbit.capability_jwt_secret'), 'HS256'));
        expect($claims['scopes'])->toEqualCanonicalizing($scopes);
    }

    // W2 v2 narrows discover to the Researcher's tools (p1.roles_v0): no graph, propose or artifact read.
    $run = rpRun($this->clientA);
    rpTick();
    $discover = rpStep($run, 'discover');
    expect(asOwner(fn () => CapabilityToken::query()->where('step_id', $discover->id)->sole()->scopes))
        ->toEqualCanonicalizing(['context:read', 'knowledge:read', 'web:read', 'artifact:write'])
        ->and(RoleScopes::forRole('researcher'))->toContain(...array_map(fn ($s) => CapabilityScope::from($s), ['graph:read', 'knowledge:propose']));
});

it('refuses a step definition whose scopes widen beyond the role, drop context:read, or are malformed', function (string $role, mixed $scopes, string $message): void {
    $load = fn () => asOwner(fn () => app(LoadWorkflowDefinitions::class)->handle(rpAskDefinitionDir($role, ['scopes' => $scopes])));
    expect($load)->toThrow(InvalidWorkflowDefinition::class, $message);
})->with([
    'writer asks for web:read' => ['writer', ['context:read', 'web:read'], 'scope web:read is not in the writer role\'s row'],
    'strategist asks for image:generate' => ['strategist', ['context:read', 'image:generate'], 'scope image:generate is not in the strategist role\'s row'],
    'no context:read' => ['writer', ['knowledge:read'], 'scopes must include context:read'],
    'unknown scope' => ['writer', ['context:read', 'root:all'], 'unknown capability scope'],
    'duplicate' => ['writer', ['context:read', 'context:read'], 'listed twice'],
    'empty' => ['writer', [], 'scopes must be a non-empty list'],
    'not a list' => ['writer', 'context:read', 'scopes must be a non-empty list'],
]);

it('narrows to the intersection with the role row at issuance', function (): void {
    $definition = asOwner(fn (): WorkflowDefinition => app(WorkflowDefinitions::class)->latestActive('ask_writer'));
    $step = $definition->steps[0];
    // A step built with a scope outside the role's row (as if the matrix shrank after loading).
    $widened = new StepDefinition(
        key: $step->key, role: 'writer', model: $step->model, effort: $step->effort, inputFrom: [], brief: $step->brief,
        outputSchema: $step->outputSchema, maxTurns: 3, maxBudgetUsd: $step->maxBudgetUsd, imageBudgetUsd: $step->imageBudgetUsd,
        deadlineSeconds: 300, gate: 'none', parallelGroup: null, maxAttempts: 1,
        scopes: [CapabilityScope::ContextRead, CapabilityScope::WebRead],
    );
    expect(array_map(fn ($s) => $s->value, $widened->tokenScopes()))->toBe(['context:read'])
        ->and(array_map(fn ($s) => $s->value, $step->tokenScopes()))->toBe(['context:read', 'graph:read', 'knowledge:read', 'artifact:read']);
});

it('deactivates scope-less ask versions on load and never selects one, even with v2 inactive', function (): void {
    $v2 = asOwner(fn () => StoredWorkflowDefinition::query()->where('key', 'ask_writer')->where('version', 2)->sole());
    $legacy = $v2->definition;
    $legacy['version'] = 1;
    unset($legacy['steps'][0]['scopes']);
    // A v1 row as it was loaded before scope narrowing (full role scopes).
    $row = asOwner(fn () => StoredWorkflowDefinition::query()->create(['key' => 'ask_writer', 'version' => 1, 'name' => $legacy['name'], 'definition' => $legacy, 'checksum' => hash('sha256', 'legacy'), 'active' => true]));

    // The data fix runs with orbit:workflows:load.
    $this->artisan('orbit:workflows:load')->assertSuccessful();
    expect(asOwner(fn () => $row->fresh()->active))->toBeFalse()
        ->and(app(LoadWorkflowDefinitions::class)->handleAll()['deactivated'])->toBe([]);

    // Even if someone re-activates v1 and deactivates v2, the scope-less version is never used.
    asOwner(fn () => StoredWorkflowDefinition::query()->whereKey($row->id)->update(['active' => true]));
    asOwner(fn () => $v2->update(['active' => false]));
    rpAsk($this->owner, 'writer', ['question' => 'Caption?', 'client_id' => $this->clientA->id], 'legacy')
        ->assertStatus(409)->assertJsonPath('error.code', 'ask_unavailable')->assertJsonPath('error.reason_code', 'definition_invalid');
    expect(rpPanel($this->owner, 'writer')->json('data.role.ask'))->toMatchArray(['available' => false, 'reason_code' => 'definition_invalid'])
        ->and(asOwner(fn () => WorkflowRun::query()->count()))->toBe(0)
        ->and(fn () => asOwner(fn () => app(WorkflowDefinitions::class)->find('ask_writer', 1)))->toThrow(InvalidWorkflowDefinition::class, 'must declare read-only scopes');
});

it('refuses an ask definition without scopes or with a non-read scope', function (): void {
    $dir = rpAskDefinitionDir('writer', []);
    $file = "{$dir}/ask_writer.json";
    $d = json_decode((string) file_get_contents($file), true);
    unset($d['steps'][0]['scopes']);
    file_put_contents($file, json_encode($d, JSON_UNESCAPED_SLASHES));
    expect(fn () => asOwner(fn () => app(LoadWorkflowDefinitions::class)->handle($dir)))->toThrow(InvalidWorkflowDefinition::class, 'must declare read-only scopes');

    // artifact:write is in the writer's row, but an ask step may only read.
    expect(fn () => asOwner(fn () => app(LoadWorkflowDefinitions::class)->handle(rpAskDefinitionDir('writer', ['scopes' => ['context:read', 'artifact:write']]))))
        ->toThrow(InvalidWorkflowDefinition::class, 'scope artifact:write is not a read scope');
});

it('reports ask availability with a reason code and the agent readiness', function (): void {
    expect(rpPanel($this->owner, 'researcher')->json('data.role.ask'))->toBe(['available' => true, 'reason_code' => null, 'reason' => null, 'test_mode' => false, 'agent' => 'live']);
    $this->agent->readiness = AgentReadiness::TestMode;
    expect(rpPanel($this->owner, 'researcher')->json('data.role.ask'))->toMatchArray(['available' => true, 'test_mode' => true, 'agent' => 'test_mode']);
    $this->agent->readiness = AgentReadiness::Unreachable;
    expect(rpPanel($this->owner, 'researcher')->json('data.role.ask'))->toMatchArray(['test_mode' => false, 'agent' => 'unreachable']);

    expect(rpPanel($this->owner, 'director')->json('data.role.ask.reason_code'))->toBe('director_session')
        ->and(rpPanel($this->owner, 'template_studio')->json('data.role.ask.reason_code'))->toBe('codex_role');
    asOwner(fn () => StoredWorkflowDefinition::query()->where('key', 'ask_localizer')->update(['active' => false]));
    expect(rpPanel($this->owner, 'localizer')->json('data.role.ask.reason_code'))->toBe('definition_inactive');
    rpAsk($this->owner, 'localizer', ['question' => 'Arabic?', 'client_id' => $this->clientA->id])->assertStatus(409)->assertJsonPath('error.reason_code', 'definition_inactive');
    rpAsk($this->owner, 'director', ['question' => 'Status?', 'client_id' => $this->clientA->id], 'd')->assertJsonPath('error.reason_code', 'director_session');
});

it('follows one step through the step tab: queued, blocked, then the completed answer', function (): void {
    $ask = rpAsk($this->owner, 'researcher', ['question' => 'Newroz date?', 'client_id' => $this->clientA->id])->assertCreated();
    $stepId = $ask->json('data.step_id');

    $queued = rpPanel($this->owner, 'researcher', ['tab' => 'step', 'step' => $stepId])->assertOk();
    expect($queued->json('data.tab'))->toBe('step')
        ->and($queued->json('data.data.step'))->toMatchArray([
            'step_id' => $stepId, 'run_id' => $ask->json('data.run_id'), 'client_id' => $this->clientA->id, 'client_name' => 'Hawler Bakery',
            'definition_key' => 'ask_researcher', 'step_key' => 'answer', 'status' => 'queued', 'attempt' => 1, 'ended_at' => null,
            'last_tool' => null, 'blocker' => null, 'latest_attempt_step_id' => $stepId, 'summary_for_next_role' => null, 'output' => null, 'truncated' => false,
        ]);

    rpTick();
    $step = rpStep($ask->json('data.run_id'), 'answer');
    rpTool($step, 'mcp__orbit__web_fetch');
    expect(rpPanel($this->owner, 'researcher', ['tab' => 'step', 'step' => $stepId])->json('data.data.step'))->toMatchArray(['status' => 'running', 'output' => null])
        ->and(rpPanel($this->owner, 'researcher', ['tab' => 'step', 'step' => $stepId])->json('data.data.step.last_tool.tool'))->toBe('mcp__orbit__web_fetch');

    $answer = ['answer' => 'Newroz is on 21 March.', 'sources' => [['kind' => 'url', 'ref' => 'https://gov.krd/english/news/newroz', 'fetched_at' => '2027-02-01T10:00:00Z']], 'confidence' => 'high'];
    rpComplete($this, $step, rpEnvelope($answer, 'Newroz is on 21 March.'), '0.04');
    $done = rpPanel($this->owner, 'researcher', ['tab' => 'step', 'step' => $stepId])->assertOk()->json('data.data.step');
    expect($done)->toMatchArray(['status' => 'completed', 'summary_for_next_role' => 'Newroz is on 21 March.', 'truncated' => false])
        ->and($done['output'])->toEqual($answer)
        ->and($done['ended_at'])->not->toBeNull();

    // Test mode: the step tab shows the blocker; never an answer.
    $this->agent->readiness = AgentReadiness::TestMode;
    $blocked = rpAsk($this->owner, 'researcher', ['question' => 'Another?', 'client_id' => $this->clientA->id], 'ask-2')->assertCreated();
    rpTick();
    $view = rpPanel($this->owner, 'researcher', ['tab' => 'step', 'step' => $blocked->json('data.step_id')])->json('data.data.step');
    expect([$view['status'], $view['blocker']['reason_code'], $view['blocker']['detail']['test_mode'], $view['output']])->toBe(['blocked', 'policy', true, null]);
});

it('keeps the step tab inside the role, the focus and RLS', function (): void {
    $runB = rpFinishedRun($this, $this->clientB);
    $discoverB = rpStep($runB, 'discover');

    rpPanel($this->owner, 'researcher', ['tab' => 'step', 'step' => $discoverB->id])->assertOk();
    rpPanel($this->owner, 'strategist', ['tab' => 'step', 'step' => $discoverB->id])->assertNotFound()->assertJsonPath('error.code', 'not_found');
    rpPanel($this->owner, 'researcher', ['tab' => 'step', 'step' => $discoverB->id, 'client' => $this->clientA->id])->assertNotFound();
    rpPanel($this->owner, 'researcher', ['tab' => 'step', 'step' => (string) Str::uuid()])->assertNotFound();
    rpPanel($this->owner, 'researcher', ['tab' => 'step'])->assertUnprocessable();

    $panel = app(GetRolePanel::class);
    expect(fn () => app(DatabaseScope::class)->runAsClient(ClientId::fromString($this->clientA->id), fn () => $panel->handle(RoleCatalog::find('researcher'), [], 'step', null, false, stepId: $discoverB->id)))
        ->toThrow(StepNotInPanel::class);
});

it('requires view-costs for the cost tab', function (): void {
    Gate::define('view-costs', fn (): bool => false);
    rpPanel($this->owner, 'researcher', ['tab' => 'cost'])->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    rpPanel($this->owner, 'researcher', ['tab' => 'history'])->assertOk();
});

it('throttles asks at 10 per minute per user', function (): void {
    $body = ['question' => 'Hi?', 'client_id' => $this->clientA->id];
    foreach (range(1, 10) as $i) {
        rpAsk($this->owner, 'researcher', $body, 'same-key')->assertCreated();
    }
    rpAsk($this->owner, 'researcher', $body, 'same-key')->assertStatus(429)->assertJsonPath('error.code', 'throttled');
    // Another user has their own allowance.
    $other = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    rpAsk($other, 'researcher', $body, 'same-key')->assertCreated();
});

it('refuses the same Idempotency-Key for a different role or client', function (): void {
    rpAsk($this->owner, 'researcher', ['question' => 'Q?', 'client_id' => $this->clientA->id], 'k')->assertCreated();
    rpAsk($this->owner, 'strategist', ['question' => 'Q?', 'client_id' => $this->clientA->id], 'k')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    rpAsk($this->owner, 'researcher', ['question' => 'Q?', 'client_id' => $this->clientB->id], 'k')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    expect(asOwner(fn () => WorkflowRun::query()->count()))->toBe(1);
});

function rpStop(User $user, string $runId, ?string $key = 'stop-1'): TestResponse
{
    return test()->actingAs($user)->postJson("/api/v1/runs/{$runId}/stop", [], $key === null ? [] : ['Idempotency-Key' => $key]);
}

it('stops a run through CancelRun, idempotently, for control-ai only', function (): void {
    $ask = rpAsk($this->owner, 'researcher', ['question' => 'Q?', 'client_id' => $this->clientA->id])->assertCreated();
    $runId = $ask->json('data.run_id');
    rpTick();

    $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
    rpStop($producer, $runId)->assertForbidden();
    rpStop($this->owner, $runId, null)->assertUnprocessable();

    expect(rpStop($this->owner, $runId)->assertOk()->json('data'))->toBe(['run_id' => $runId, 'status' => 'cancelled', 'changed' => true])
        ->and(rpStop($this->owner, $runId)->assertOk()->json('data.changed'))->toBeFalse()
        ->and(rpStep($runId, 'answer')->status)->toBe('cancelled')
        ->and(asOwner(fn () => Event::query()->where('run_id', $runId)->where('type', 'run.cancelled')->sole()->actor))->toBe("user:{$this->owner->id}")
        ->and(Queue::pushed(InterruptAgentStep::class))->toHaveCount(1);

    // The same key for another run is refused; a completed run cannot be stopped.
    $other = rpRun($this->clientA);
    rpStop($this->owner, $other->id)->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    $done = rpRun($this->clientA);
    asOwner(fn () => WorkflowRun::query()->whereKey($done->id)->update(['status' => 'completed']));
    rpStop($this->owner, $done->id, 'stop-done')->assertStatus(409)->assertJsonPath('error.code', 'run_terminal');
    rpStop($this->owner, (string) Str::uuid(), 'stop-x')->assertNotFound()->assertJsonPath('error.code', 'not_found');
});

it('stops only runs visible to the caller\'s scope', function (): void {
    $runB = rpRun($this->clientB);

    // Under client A's scope, client B's run does not exist.
    expect(fn () => app(DatabaseScope::class)->runAsClient(ClientId::fromString($this->clientA->id), fn () => app(StopRun::class)->handle($runB->id, $this->owner, 'scoped')))
        ->toThrow(RunNotStoppable::class, 'Not found.');
    expect(asOwner(fn () => WorkflowRun::query()->find($runB->id)->status))->toBe('queued');

    // The owner sees every client and may stop it.
    rpStop($this->owner, $runB->id, 'owner-stop')->assertOk()->assertJsonPath('data.changed', true);
});
