<?php

declare(strict_types=1);

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Events\Application\GetOfficeSnapshot;
use App\Modules\Events\Application\SetAiPaused;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Application\CheckBudget;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\BudgetExceeded;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Contracts\StepCompletePayload;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Application\CancelRun;
use App\Modules\Workflows\Application\CompleteStep;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\QueueReadySteps;
use App\Modules\Workflows\Application\RecoverInterruptedRuns;
use App\Modules\Workflows\Application\ResumePausedSteps;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Domain\AgentService\AgentStartTombstoned;
use App\Modules\Workflows\Domain\InvalidWorkflowDefinition;
use App\Modules\Workflows\Infrastructure\ApplyAiPause;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\ContextPack;
use App\Modules\Workflows\Infrastructure\Handoff;
use App\Modules\Workflows\Infrastructure\InterruptAgentStep;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Regression tests for the p1.workflow_engine_v0 code and security reviews
 * (docs/evidence/phase-1/workflow_engine_v0/review.md maps each finding here).
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    app(LoadWorkflowDefinitions::class)->handle();
    $this->client = makeClient('Review Client');
});

function rRun(object $t, string $key = 'r-1'): WorkflowRun
{
    return app(StartWorkflowRun::class)->handle('occasion_brief', $t->client, ['kind' => 'test', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], $key);
}

function rTick(): array
{
    return app(StartReadySteps::class)->handle();
}

function rStep(WorkflowRun $run, string $key = 'discover'): RunStep
{
    return asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', $key)->orderByDesc('attempt')->firstOrFail());
}

/** @return list<string> */
function rEvents(WorkflowRun $run): array
{
    return asOwner(fn () => Event::query()->where('run_id', $run->id)->orderBy('seq')->get()->map(fn (Event $e): string => $e->type instanceof BackedEnum ? (string) $e->type->value : (string) $e->type)->all());
}

function rOutput(string $key): array
{
    $output = $key === 'discover'
        ? ['window' => ['from' => '2027-03-01', 'to' => '2027-05-31'], 'occasions' => [], 'memo_artifact_id' => null, 'coverage' => ['registry' => 'empty', 'web_search' => 'not_configured', 'web_fetch' => 'used']]
        : ['recommendations' => [['occasion' => 'Newroz', 'date' => '2027-03-21', 'angle' => 'a', 'rationale' => 'r', 'formats' => ['graphic'], 'lead_time_days' => 10, 'risks' => [], 'occasion_id' => null, 'source_ids' => []]], 'not_recommended' => [], 'strategy_artifact_id' => null];

    return ['summary_for_next_role' => "Summary from {$key}", 'output' => $output, 'evidence' => [], 'confidence' => 'medium', 'open_questions' => [], 'requests' => []];
}

function rBody(array $structuredOutput, string $session, float $cost = 0.25): array
{
    return [
        'structured_output' => $structuredOutput,
        'usage' => [],
        'model_usage' => ['claude-sonnet-5-5' => ['inputTokens' => 10, 'outputTokens' => 10, 'cacheReadInputTokens' => 0, 'cacheCreationInputTokens' => 0, 'costUSD' => $cost]],
        'total_cost_usd_estimate' => $cost,
        'num_turns' => 3,
        'session_id' => $session,
    ];
}

function rComplete(RunStep $step, array $body, string $jwt): TestResponse
{
    return test()->flushHeaders()->postJson("/internal/v1/steps/{$step->id}/complete", $body, [
        'Authorization' => 'Bearer '.config('orbit.service_token'),
        'X-Capability-Token' => $jwt,
    ]);
}

function roleState(string $role): string
{
    return collect(asOwner(fn () => app(GetOfficeSnapshot::class)->handle())['roles'])->firstWhere('key', $role)['state'];
}

describe('H1: start answers that are lost, busy or ambiguous', function (): void {
    it('treats 503 busy as not started: queued again, reservation released, token revoked, no event', function (): void {
        $this->agent->script = ['busy'];
        $run = rRun($this);

        expect(rTick()['requeued'])->toBe([rStep($run)->id]);
        $step = rStep($run);
        expect([$step->status, $step->session_id, $step->reservation_released_at !== null, $step->start_count])->toBe(['queued', null, true, 1])
            ->and(asOwner(fn () => CapabilityToken::query()->where('step_id', $step->id)->whereNull('revoked_at')->count()))->toBe(0)
            ->and(rEvents($run))->toBe(['run.created', 'step.queued']);

        // The next tick is a new start with a new identity.
        rTick();
        expect($this->agent->starts[1]['key'])->toBe("step:{$step->id}:start:2")
            ->and(rStep($run)->session_id)->toBe($this->agent->sessionFor("step:{$step->id}:start:2"));
    });

    it('retries an ambiguous start with the same key and shows it as queued until the agent answers', function (): void {
        $this->agent->script = ['unavailable'];
        $run = rRun($this);

        expect(rTick()['starting'])->toBe([rStep($run)->id])
            ->and(roleState('researcher'))->toBe('queued');

        expect(rTick()['started'])->toBe([rStep($run)->id]);
        $keys = array_column($this->agent->starts, 'key');
        expect($keys)->toHaveCount(2)->and($keys[0])->toBe($keys[1])
            ->and(roleState('researcher'))->toBe('working')
            ->and(rEvents($run))->toBe(['run.created', 'step.queued', 'step.started']);
    });

    it('gets the existing session back when the session started but the answer was lost', function (): void {
        $this->agent->script = ['lost_answer'];
        $run = rRun($this);
        $step = rStep($run);

        rTick();
        expect(rStep($run)->session_id)->toBeNull();
        rTick();

        expect(rStep($run)->session_id)->toBe($this->agent->sessionFor("step:{$step->id}:start:1"))
            ->and(asOwner(fn () => Event::query()->where('type', 'step.started')->count()))->toBe(1);
    });

    it('gives up after five calls; releases the reservation only when the agent confirms nothing ran', function (): void {
        $this->agent->onStart = 'unavailable';
        $run = rRun($this);
        for ($i = 0; $i < StartReadySteps::MAX_START_ATTEMPTS; $i++) {
            rTick();
        }
        expect(rStep($run)->start_attempts)->toBe(StartReadySteps::MAX_START_ATTEMPTS);

        expect(rTick()['failed'])->toBe([rStep($run)->id]);
        $step = rStep($run);
        expect([$step->status, $step->error['class'], $step->error['interrupt'], $step->reservation_released_at !== null])->toBe(['failed', 'start_unconfirmed', 'not_found', true])
            ->and(asOwner(fn () => Blocker::query()->where('step_id', $step->id)->sole()->reason_code))->toBe('recovery');
    });

    it('keeps the reservation when the agent knows a start it never confirmed', function (): void {
        $this->agent->script = ['lost_answer'];
        $run = rRun($this);
        rTick();
        // Every retry is lost too, so Laravel never learns the session id.
        $this->agent->onStart = 'unavailable';
        $this->agent->script = array_fill(0, 10, 'unavailable');
        for ($i = 0; $i < StartReadySteps::MAX_START_ATTEMPTS; $i++) {
            rTick();
        }

        $step = rStep($run);
        expect([$step->status, $step->error['interrupt'], $step->reservation_released_at])->toBe(['failed', 'aborted', null]);
    });

    it('treats 429 like busy', function (): void {
        $this->agent->onStart = 'busy'; // the HTTP mapping of 429 and 408 is in DefinitionsAndContractsTest
        $run = rRun($this);

        rTick();
        expect(rStep($run)->status)->toBe('queued');
    });
});

describe('H2: a cancel during the start window', function (): void {
    it('stores the session, revokes the token and interrupts when the run is cancelled inside startStep', function (): void {
        $run = rRun($this);
        $this->agent->duringStart = fn () => app(CancelRun::class)->handle($run->id);

        rTick();

        $step = rStep($run);
        expect([$step->status, $step->session_id])->toBe(['cancelled', $this->agent->sessionFor("step:{$step->id}:start:1")])
            ->and(asOwner(fn () => CapabilityToken::query()->where('step_id', $step->id)->whereNull('revoked_at')->count()))->toBe(0)
            ->and(asOwner(fn () => Event::query()->where('type', 'step.started')->count()))->toBe(0);
        Queue::assertPushed(InterruptAgentStep::class, fn (InterruptAgentStep $j) => $j->stepId === $step->id);
    });

    it('does not retry a cancelled start and releases its reservation once the agent confirms nothing ran', function (): void {
        $this->agent->script = ['unavailable'];
        $run = rRun($this);
        rTick();
        app(CancelRun::class)->handle($run->id);

        rTick();
        expect($this->agent->starts)->toHaveCount(1);

        app()->call([new InterruptAgentStep(rStep($run)->id, rStep($run)->start_count), 'handle']);
        expect(rStep($run)->reservation_released_at)->not->toBeNull();
    });
});

describe('H3 and D3: approval gates per step', function (): void {
    it('never promotes the dependent of a gated step, even when a sibling block leaves the run blocked', function (): void {
        $run = makeRun($this->client); // running
        [$blocked, $gated, $dependent] = asOwner(function () use ($run): array {
            $a = RunStep::query()->create(['run_id' => $run->id, 'key' => 'root_a', 'role_key' => 'researcher', 'status' => 'blocked']);
            $b = RunStep::query()->create(['run_id' => $run->id, 'key' => 'root_b', 'role_key' => 'strategist', 'status' => 'completed', 'awaiting_approval_kind' => 'brief']);
            $c = RunStep::query()->create(['run_id' => $run->id, 'key' => 'after_b', 'role_key' => 'writer', 'status' => 'pending']);
            WorkflowRun::query()->whereKey($run->id)->update(['status' => 'blocked']);

            return [$a, $b, $c];
        });
        DB::table('step_dependencies')->insert(['step_id' => $dependent->id, 'depends_on_step_id' => $gated->id]);

        expect(app(QueueReadySteps::class)->handle())->toBe([])
            ->and(asOwner(fn () => RunStep::query()->find($dependent->id)?->status))->toBe('pending');

        // Control: once no approval is owed, the same step is promoted.
        asOwner(fn () => RunStep::query()->whereKey($gated->id)->update(['awaiting_approval_kind' => null]));
        expect(app(QueueReadySteps::class)->handle())->toBe([$dependent->id]);
    });

    it('records the approval owed when a gated step completes in a blocked run, and leaves the run blocked', function (): void {
        $run = rRun($this);
        rTick();
        $discover = rStep($run);
        rComplete($discover, rBody(rOutput('discover'), (string) $discover->session_id), $this->agent->startFor($discover->id)->capabilityToken)->assertOk();
        rTick();
        $assess = rStep($run, 'assess');
        asOwner(fn () => WorkflowRun::query()->whereKey($run->id)->update(['status' => 'blocked']));

        rComplete($assess, rBody(rOutput('assess'), (string) $assess->session_id), $this->agent->startFor($assess->id)->capabilityToken)->assertOk();

        expect(rStep($run, 'assess')->awaiting_approval_kind)->toBe('brief')
            ->and(asOwner(fn () => WorkflowRun::query()->find($run->id)?->status))->toBe('blocked')
            ->and(asOwner(fn () => Event::query()->where('type', 'step.awaiting_approval')->sole()->payload))->toEqual(['step_id' => $assess->id, 'kind' => 'brief']);
    });

    it('refuses a definition whose gated step has a parallel sibling', function (): void {
        $d = json_decode((string) file_get_contents(database_path('workflows/occasion_brief.json')), true);
        $d['steps'][1]['input_from'] = [];
        $dir = sys_get_temp_dir().'/orbit-defs-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/occasion_brief.json", json_encode($d));

        app(LoadWorkflowDefinitions::class)->handle($dir);
    })->throws(InvalidWorkflowDefinition::class, 'parallel sibling');
});

describe('M1: pause reaches running work', function (): void {
    it('answers heartbeats with 409 paused', function (): void {
        $run = rRun($this);
        rTick();
        $step = rStep($run);
        asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));

        $this->withToken($this->agent->startFor($step->id)->capabilityToken)->postJson("/internal/v1/steps/{$step->id}/heartbeat")
            ->assertStatus(409)->assertJsonPath('error.code', 'paused');
    });

    it('blocks and interrupts running steps on pause, and re-queues them as a new start on resume', function (): void {
        $owner = asOwner(fn () => User::query()->create(['name' => 'Owner', 'email' => 'o@orbit.test', 'password' => 'x', 'locale' => 'en', 'role_rbac' => 'owner']));
        $run = rRun($this);
        rTick();
        $step = rStep($run);
        $firstSession = $step->session_id;

        app(SetAiPaused::class)->handle(true, $owner);
        Queue::assertPushed(ApplyAiPause::class, fn (ApplyAiPause $j) => $j->paused === true);
        app()->call([new ApplyAiPause(true), 'handle']);

        $paused = rStep($run);
        expect([$paused->status, asOwner(fn () => Blocker::query()->where('step_id', $step->id)->sole()->reason_code)])->toBe(['blocked', 'paused'])
            ->and(asOwner(fn () => CapabilityToken::query()->where('step_id', $step->id)->whereNull('revoked_at')->count()))->toBe(0);
        Queue::assertPushed(InterruptAgentStep::class, fn (InterruptAgentStep $j) => $j->stepId === $step->id);
        expect(rTick()['status'])->toBe('paused');

        app(SetAiPaused::class)->handle(false, $owner);
        app()->call([new ApplyAiPause(false), 'handle']);
        expect([rStep($run)->status, asOwner(fn () => WorkflowRun::query()->find($run->id)?->status)])->toBe(['queued', 'running']);

        // M4: the restart is a new start: new key, new session, a second step.started.
        rTick();
        $restarted = rStep($run);
        expect($this->agent->starts[1]['key'])->toBe("step:{$step->id}:start:2")
            ->and($restarted->session_id)->not->toBe($firstSession)->not->toBeNull()
            ->and(asOwner(fn () => Event::query()->where('type', 'step.started')->count()))->toBe(2);
    });

    it('sends nothing and re-queues a step paused between the budget gate and the agent call', function (): void {
        $run = rRun($this);
        // The pause commits right after the budget gate started the step.
        RunStep::updated(function (RunStep $s): void {
            if ($s->wasChanged('status') && $s->status === 'running') {
                SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]);
            }
        });

        rTick();

        $step = rStep($run);
        expect([$step->status, $step->reservation_released_at !== null])->toBe(['queued', true])
            ->and($this->agent->starts)->toBe([])
            ->and(asOwner(fn () => CapabilityToken::query()->where('step_id', $step->id)->count()))->toBe(0);
    });

    it('blocks and interrupts a step whose session starts while the pause is set', function (): void {
        $run = rRun($this);
        $this->agent->duringStart = fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]);

        rTick();

        $step = rStep($run);
        expect([$step->status, $step->session_id !== null])->toBe(['blocked', true])
            ->and(asOwner(fn () => Blocker::query()->where('step_id', $step->id)->sole()->reason_code))->toBe('paused')
            ->and(asOwner(fn () => Event::query()->where('type', 'step.started')->count()))->toBe(0);
        Queue::assertPushed(InterruptAgentStep::class);
    });
});

describe('D1 and M2: completion credentials and early completions', function (): void {
    it('adopts the session of a completion that arrives before the start is accepted', function (): void {
        $run = rRun($this);
        $this->agent->duringStart = function ($payload, string $session) use ($run): void {
            $step = rStep($run);
            rComplete($step, rBody(rOutput('discover'), $session), $payload->capabilityToken)->assertOk();
        };

        rTick();

        $step = rStep($run);
        expect([$step->status, $step->session_id])->toBe(['completed', $this->agent->sessionFor("step:{$step->id}:start:1")])
            ->and(rEvents($run))->toBe(['run.created', 'step.queued', 'step.started', 'step.completed', 'handoff.created']);
        Queue::assertNotPushed(InterruptAgentStep::class);
    });

    it('answers session_pending for a step that has no session and is not running', function (): void {
        $this->agent->script = ['busy'];
        $run = rRun($this);
        rTick(); // back to queued, its token revoked
        $step = rStep($run);

        rComplete($step, rBody(rOutput('discover'), 'some-session'), $this->agent->startFor($step->id)->capabilityToken)
            ->assertStatus(409)->assertJsonPath('error.code', 'session_pending');
    });

    it('accepts a revoked or expired token on the completion route only', function (): void {
        $run = rRun($this);
        rTick();
        $step = rStep($run);
        $jwt = $this->agent->startFor($step->id)->capabilityToken;
        asOwner(fn () => CapabilityToken::query()->where('step_id', $step->id)->update(['revoked_at' => now()]));
        $this->travel(2)->hours();

        $this->withToken($jwt)->postJson("/internal/v1/steps/{$step->id}/heartbeat")->assertUnauthorized();
        rComplete($step, rBody(rOutput('discover'), (string) $step->session_id), $jwt)->assertOk();
    });

    it('refuses a forged capability JWT', function (): void {
        $run = rRun($this);
        rTick();
        $step = rStep($run);
        [$h, $p] = explode('.', $this->agent->startFor($step->id)->capabilityToken);

        rComplete($step, rBody(rOutput('discover'), (string) $step->session_id), "{$h}.{$p}.forged")->assertUnauthorized();
    });
});

it('M3: a retried receiving step keeps the handoffs addressed to its earlier attempt', function (): void {
    $run = rRun($this);
    rTick();
    $discover = rStep($run);
    rComplete($discover, rBody(rOutput('discover'), (string) $discover->session_id, 0.10), $this->agent->startFor($discover->id)->capabilityToken)->assertOk();
    rTick();
    $lostAssess = rStep($run, 'assess');

    app(RecoverInterruptedRuns::class)->handle(CarbonImmutable::now()->addMinutes(3));
    rTick();
    $retry = rStep($run, 'assess');

    $pack = asOwner(fn () => ContextPack::query()->where('step_id', $retry->id)->sole());
    expect($retry->id)->not->toBe($lostAssess->id)
        ->and(asOwner(fn () => Handoff::query()->sole()->to_step_id))->toBe($lostAssess->id)
        ->and($pack->content['untrusted']['handoffs'][0]['summary'])->toBe('Summary from discover');
});

it('M5: a TTL change after the start does not roll back a completion', function (): void {
    $run = rRun($this);
    rTick();
    $step = rStep($run);
    config(['orbit.capability_ttl_seconds' => 600]); // below discover's 900 s deadline

    rComplete($step, rBody(rOutput('discover'), (string) $step->session_id), $this->agent->startFor($step->id)->capabilityToken)->assertOk();
});

it('M6: limits request payload size inside the envelope', function (): void {
    $run = rRun($this);
    rTick();
    $step = rStep($run);
    $output = rOutput('discover');
    $output['requests'] = [['kind' => 'consult', 'to' => 'strategist', 'payload' => array_fill_keys(array_map(fn ($i) => "k{$i}", range(1, 51)), 1)]];

    rComplete($step, rBody($output, (string) $step->session_id), $this->agent->startFor($step->id)->capabilityToken)
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_output');
});

describe('lows', function (): void {
    it('refuses an idempotency key reused with a different trigger', function (): void {
        rRun($this, 'same');
        app(StartWorkflowRun::class)->handle('occasion_brief', $this->client, ['kind' => 'other'], 'same');
    })->throws(IdempotencyConflict::class);

    it('refuses a handoff to a step of another run', function (): void {
        $a = makeRun($this->client);
        $b = makeRun($this->client);
        [$from, $to] = asOwner(fn () => [
            RunStep::query()->create(['run_id' => $a->id, 'key' => 'x', 'role_key' => 'researcher', 'status' => 'completed']),
            RunStep::query()->create(['run_id' => $b->id, 'key' => 'y', 'role_key' => 'strategist', 'status' => 'pending']),
        ]);

        asOwner(fn () => Handoff::query()->create(['run_id' => $a->id, 'from_step_id' => $from->id, 'to_step_id' => $to->id, 'summary' => 's', 'artifact_ids' => []]));
    })->throws(QueryException::class, 'same run and client');

    it('refuses a context pack read by a token for the same step id but another run', function (): void {
        $run = rRun($this);
        rTick();
        $start = $this->agent->startFor(rStep($run)->id);
        $other = makeRun($this->client);
        $jwt = app(IssueCapabilityToken::class)->handle(ClientId::fromString($this->client->id), 'researcher', [CapabilityScope::ContextRead], $other->id, $start->stepId);

        $this->withToken($jwt)->getJson("/internal/v1/context/{$start->contextPackId}")->assertForbidden();
    });
});

/*
 * Security re-review of ddce645..ac10055: lost spend and reservation timing.
 */

/** Pause S1, resume: the step is queued for a restart. Returns [run, step, S1 session, S1 JWT]. */
function pausedAndResumed(object $t): array
{
    $owner = asOwner(fn () => User::query()->create(['name' => 'Owner', 'email' => 'o'.bin2hex(random_bytes(3)).'@orbit.test', 'password' => 'x', 'locale' => 'en', 'role_rbac' => 'owner']));
    $run = rRun($t);
    rTick();
    $s1 = rStep($run);
    $jwt = $t->agent->startFor($s1->id)->capabilityToken;
    app(SetAiPaused::class)->handle(true, $owner);
    app()->call([new ApplyAiPause(true), 'handle']);
    app(SetAiPaused::class)->handle(false, $owner);
    app()->call([new ApplyAiPause(false), 'handle']);
    expect(rStep($run)->status)->toBe('queued');

    return [$run, $s1, (string) $s1->session_id, $jwt];
}

/** Runs `$then` once, inside the budget gate's transaction, right after the restart (start 2). */
function inRestartWindow(Closure $then): void
{
    RunStep::updated(function (RunStep $s) use ($then): void {
        static $done = false;
        if (! $done && $s->wasChanged('status') && $s->status === 'running' && $s->start_count === 2) {
            $done = true;
            $then($s);
        }
    });
}

describe('re-review M1: late completion from a superseded session', function (): void {
    it('records the old session\'s costs without touching the restarted step or its reservation', function (): void {
        [$run, $s1, $session1, $jwt1] = pausedAndResumed($this);
        rTick();
        $s2 = rStep($run);
        expect($s2->session_id)->not->toBe($session1)->and($s2->start_count)->toBe(2);

        rComplete($s2, rBody(rOutput('discover'), $session1, 0.40), $jwt1)->assertStatus(409)->assertJsonPath('error.code', 'step_not_running');

        $after = rStep($run);
        expect([$after->status, $after->session_id, $after->reservation_released_at, $after->max_budget_usd])->toBe(['running', $s2->session_id, null, '4.000000'])
            ->and(asOwner(fn () => CostLedgerEntry::query()->where('step_id', $s2->id)->sole()->idempotency_key))->toStartWith("step:{$s2->id}:session:{$session1}:")
            ->and(asOwner(fn () => Event::query()->where('type', 'step.completed')->count()))->toBe(0);

        // The old session's spend does not shrink the new start's reservation: 0.40 spent + 4.00
        // reserved, so 3.61 more does not fit the 8.00 run budget (it would at 0.40 + 3.60).
        $assess = rStep($run, 'assess');
        expect(fn () => app(CheckBudget::class)->assertStepFits($assess, Usd::of('3.61')))
            ->toThrow(BudgetExceeded::class);
        app(CheckBudget::class)->assertStepFits($assess, Usd::of('3.60'));
    });
});

describe('re-review M2: interrupt tombstones', function (): void {
    it('refuses a start that an interrupt overtook; releases the reservation once and stores no session', function (): void {
        $run = rRun($this);
        $released = null;
        $this->agent->beforeStart = function ($payload) use (&$released): void {
            // The owner pauses while the start is in flight; the interrupt reaches the agent first.
            SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]);
            app()->call([new ApplyAiPause(true), 'handle']);
            app()->call([new InterruptAgentStep($payload->stepId, 1), 'handle']);
            $released = asOwner(fn () => RunStep::query()->find($payload->stepId)?->reservation_released_at);
        };

        rTick();

        $step = rStep($run);
        expect($released)->not->toBeNull()
            ->and([$step->status, $step->session_id])->toBe(['blocked', null])
            ->and($step->reservation_released_at?->eq($released))->toBeTrue()
            ->and($this->agent->sessionFor("step:{$step->id}:start:1"))->toBeNull()
            ->and(asOwner(fn () => Event::query()->where('type', 'step.started')->count()))->toBe(0);
    });

    it('makes giveUp release only under a tombstoning 404', function (): void {
        $this->agent->onStart = 'unavailable';
        $run = rRun($this);
        for ($i = 0; $i <= StartReadySteps::MAX_START_ATTEMPTS; $i++) {
            rTick();
        }
        $step = rStep($run);
        expect([$step->status, $step->error['interrupt'], $step->reservation_released_at !== null])->toBe(['failed', 'not_found', true])
            ->and(end($this->agent->interrupts)['key'])->toBe("step:{$step->id}:interrupt:1");
        // The tombstoned start can never run afterwards.
        $this->agent->onStart = 'ok';
        expect(fn () => $this->agent->startStep($this->agent->startFor($step->id), "step:{$step->id}:start:1"))
            ->toThrow(AgentStartTombstoned::class);
    });
});

describe('re-review M3: the window between the budget gate and prepare', function (): void {
    it('(a) a stale session completing in the window records its costs and does not finish the restarted step', function (): void {
        [$run, $s1, $session1, $jwt1] = pausedAndResumed($this);
        $answer = null;
        inRestartWindow(function (RunStep $s) use ($session1, $jwt1, &$answer): void {
            $answer = rComplete($s, rBody(rOutput('discover'), $session1, 0.40), $jwt1)->status();
        });

        rTick();

        $step = rStep($run);
        expect($answer)->toBe(409)
            ->and([$step->status, $step->start_count])->toBe(['running', 2])
            ->and($step->session_id)->not->toBe($session1)->not->toBeNull()
            ->and(asOwner(fn () => CostLedgerEntry::query()->where('step_id', $step->id)->count()))->toBe(1)
            ->and(asOwner(fn () => Event::query()->where('type', 'step.completed')->count()))->toBe(0);
    });

    it('(b) a cancel in the window releases the re-taken reservation', function (): void {
        [$run] = pausedAndResumed($this);
        inRestartWindow(fn (RunStep $s) => app(CancelRun::class)->handle($s->run_id));

        rTick();

        $step = rStep($run);
        expect([$step->status, $step->session_id, $step->reservation_released_at !== null])->toBe(['cancelled', null, true])
            ->and($this->agent->starts)->toHaveCount(1);
    });

    it('(c) a pause in the window re-queues the step, releases its reservation and leaves no live token', function (): void {
        [$run] = pausedAndResumed($this);
        inRestartWindow(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));

        rTick();

        $step = rStep($run);
        expect([$step->status, $step->session_id, $step->reservation_released_at !== null])->toBe(['queued', null, true])
            ->and($this->agent->starts)->toHaveCount(1)
            ->and(asOwner(fn () => CapabilityToken::query()->where('step_id', $step->id)->whereNull('revoked_at')->count()))->toBe(0);
    });
});

describe('re-review lows', function (): void {
    it('L4: a refused retry fails the step but keeps the reservation, and interrupts the earlier call', function (): void {
        $this->agent->script = ['unavailable', 'rejected'];
        $run = rRun($this);
        rTick();
        rTick();

        $step = rStep($run);
        expect([$step->status, $step->error['class'], $step->reservation_released_at])->toBe(['failed', 'agent_rejected', null]);
        Queue::assertPushed(InterruptAgentStep::class, fn (InterruptAgentStep $j) => $j->stepId === $step->id && $j->startCount === 1);
    });

    it('L5: resume puts the run in awaiting_approval when a latest attempt owes an approval', function (): void {
        $run = makeRun($this->client);
        [$paused] = asOwner(function () use ($run): array {
            $a = RunStep::query()->create(['run_id' => $run->id, 'key' => 'root_a', 'role_key' => 'researcher', 'status' => 'blocked']);
            RunStep::query()->create(['run_id' => $run->id, 'key' => 'root_b', 'role_key' => 'strategist', 'status' => 'completed', 'awaiting_approval_kind' => 'brief']);
            Blocker::query()->create(['step_id' => $a->id, 'run_id' => $run->id, 'client_id' => $run->client_id, 'reason_code' => 'paused', 'detail' => []]);
            WorkflowRun::query()->whereKey($run->id)->update(['status' => 'blocked']);

            return [$a];
        });

        app(ResumePausedSteps::class)->handle();

        expect(asOwner(fn () => [RunStep::query()->find($paused->id)?->status, WorkflowRun::query()->find($run->id)?->status]))->toBe(['queued', 'awaiting_approval']);
    });

    it('L6: records the costs and blocks the step when its definition cannot be loaded', function (): void {
        $run = makeRun($this->client); // definition w2_research is not loaded
        asOwner(fn () => WorkflowRun::query()->whereKey($run->id)->update(['budget_usd' => '8.0000']));
        $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'discover', 'role_key' => 'researcher', 'status' => 'running', 'session_id' => 'sess-l6', 'start_count' => 1, 'started_at' => now()->subMinute()]));
        $jwt = app(IssueCapabilityToken::class)->handle(ClientId::fromString($this->client->id), 'researcher', [CapabilityScope::ContextRead], $run->id, $step->id);

        rComplete($step, rBody(rOutput('discover'), 'sess-l6'), $jwt)->assertStatus(409)->assertJsonPath('error.code', 'step_blocked');

        expect(asOwner(fn () => RunStep::query()->find($step->id)?->status))->toBe('blocked')
            ->and(asOwner(fn () => CostLedgerEntry::query()->where('step_id', $step->id)->count()))->toBe(1)
            ->and(asOwner(fn () => Blocker::query()->where('step_id', $step->id)->sole()->reason_code))->toBe('policy');
    });

    it('CompleteStep refuses a token row of another step', function (): void {
        $run = rRun($this);
        rTick();
        $step = rStep($run);
        $other = asOwner(fn () => CapabilityToken::query()->create(['jti' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'role_key' => 'researcher', 'scopes' => ['context:read'], 'run_id' => $run->id, 'step_id' => rStep($run, 'assess')->id, 'image_budget_usd' => '0', 'expires_at' => now()->addHour()]));

        app(CompleteStep::class)->handle($step->id, $other, StepCompletePayload::fromArray(rBody(rOutput('discover'), 's')), new stdClass);
    })->throws(InvalidArgumentException::class, 'does not belong to this step');
});
