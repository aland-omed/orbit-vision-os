<?php

declare(strict_types=1);

use App\Modules\Events\Infrastructure\Event;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\RecoverInterruptedRuns;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Domain\AgentService\AgentReadiness;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\DispatchReadySteps;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;

/*
 * The dispatcher's gates: budget, AI pause, test mode without an Anthropic key, an unreachable or
 * refusing agent service, the concurrency cap and the single-tick lock.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    app(LoadWorkflowDefinitions::class)->handle();
    $this->client = makeClient('Duhok Optics');
});

function dRun(object $t, string $key = 'd-1', mixed $client = null): WorkflowRun
{
    return app(StartWorkflowRun::class)->handle('occasion_brief', $client ?? $t->client, ['kind' => 'test'], $key);
}

function dTick(): array
{
    return app(StartReadySteps::class)->handle();
}

function dDiscover(WorkflowRun $run): RunStep
{
    return asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', 'discover')->orderByDesc('attempt')->firstOrFail());
}

function setPaused(bool $paused): void
{
    SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => $paused]]);
}

it('blocks a step whose ceiling would exceed the client\'s monthly budget, before any agent call', function (): void {
    asOwner(fn () => $this->client->update(['monthly_ai_budget_usd' => '2.00']));
    $run = dRun($this);

    $report = dTick();

    $step = dDiscover($run);
    expect([$report['blocked'], $step->status, $step->max_budget_usd])->toBe([[$step->id], 'blocked', null])
        ->and($this->agent->starts)->toBe([])
        ->and(asOwner(fn () => Blocker::query()->where('step_id', $step->id)->sole()->detail['scope'] ?? null))->toBe('client_month')
        ->and(asOwner(fn () => WorkflowRun::query()->find($run->id)?->status))->toBe('blocked')
        ->and(asOwner(fn () => CapabilityToken::query()->count()))->toBe(0);
});

it('blocks a step that would exceed the run budget', function (): void {
    $run = dRun($this);
    asOwner(fn () => WorkflowRun::query()->whereKey($run->id)->update(['budget_usd' => '3.0000']));

    dTick();

    expect(dDiscover($run)->status)->toBe('blocked')
        ->and(asOwner(fn () => Blocker::query()->sole()->reason_code))->toBe('budget')
        ->and($this->agent->starts)->toBe([]);
});

it('starts nothing while AI work is paused and resumes when it is not', function (): void {
    $run = dRun($this);
    setPaused(true);

    expect(dTick()['status'])->toBe('paused')
        ->and(dDiscover($run)->status)->toBe('queued')
        ->and($this->agent->starts)->toBe([]);

    setPaused(false);
    expect(dTick()['started'])->toBe([dDiscover($run)->id]);
});

it('re-reads the pause flag in the transaction that starts each step', function (): void {
    $run = dRun($this);
    // Paused after the tick began: the readiness call is the last moment before the start.
    $this->agent->onReadiness = fn () => setPaused(true);

    expect(dTick()['status'])->toBe('paused')
        ->and(dDiscover($run)->status)->toBe('queued')
        ->and($this->agent->starts)->toBe([]);
});

it('is a labeled test mode without an Anthropic key: the step is blocked, never started or completed', function (): void {
    $this->agent->readiness = AgentReadiness::TestMode;
    $run = dRun($this);

    dTick();

    $step = dDiscover($run);
    $blocker = asOwner(fn () => Blocker::query()->where('step_id', $step->id)->sole());
    expect([$step->status, $blocker->reason_code, $blocker->detail['test_mode'], $blocker->detail['missing_credential']])->toBe(['blocked', 'policy', true, 'ANTHROPIC_API_KEY'])
        ->and($this->agent->starts)->toBe([])
        ->and(asOwner(fn () => Event::query()->where('type', 'step.blocked')->sole()->summary))->toStartWith('Test mode')
        ->and(asOwner(fn () => Event::query()->whereIn('type', ['step.started', 'step.completed', 'run.completed'])->count()))->toBe(0);
});

it('blocks the step and releases its reservation when the agent service answers test_mode', function (): void {
    $this->agent->onStart = 'test_mode';
    $run = dRun($this);

    dTick();

    $step = dDiscover($run);
    expect([$step->status, $step->reservation_released_at !== null, $step->session_id])->toBe(['blocked', true, null])
        ->and(asOwner(fn () => CapabilityToken::query()->where('step_id', $step->id)->whereNull('revoked_at')->count()))->toBe(0)
        ->and(asOwner(fn () => Blocker::query()->sole()->detail['test_mode']))->toBeTrue();
});

it('leaves steps queued while the agent service is unreachable', function (): void {
    $this->agent->readiness = AgentReadiness::Unreachable;
    $run = dRun($this);

    expect(dTick()['status'])->toBe('agent_unreachable')
        ->and(dDiscover($run)->status)->toBe('queued')
        ->and($this->agent->starts)->toBe([]);
});

it('keeps an ambiguous start as starting, out of recovery\'s hands', function (): void {
    $this->agent->onStart = 'unavailable';
    $run = dRun($this);

    expect(dTick()['starting'])->toBe([dDiscover($run)->id]);
    $step = dDiscover($run);
    expect([$step->status, $step->session_id, $step->isStarting(), $step->reservation_released_at])->toBe(['running', null, true, null])
        ->and(asOwner(fn () => Event::query()->where('type', 'step.started')->count()))->toBe(0)
        ->and(app(RecoverInterruptedRuns::class)->handle(CarbonImmutable::now()->addMinutes(3))['recovered'])->toBe([]);
});

it('fails the step for the owner when the agent service refuses the start', function (): void {
    $this->agent->onStart = 'rejected';
    $run = dRun($this);

    expect(dTick()['failed'])->toBe([dDiscover($run)->id]);
    $step = dDiscover($run);
    expect([$step->status, $step->error['class'], $step->error['status'], $step->reservation_released_at !== null])->toBe(['failed', 'agent_rejected', 422, true])
        ->and(asOwner(fn () => Blocker::query()->sole()->reason_code))->toBe('policy')
        ->and(asOwner(fn () => WorkflowRun::query()->find($run->id)?->status))->toBe('blocked');
});

it('starts no more sessions than the concurrency cap', function (): void {
    config(['orbit.max_concurrent_steps' => 2]);
    $runs = [dRun($this, 'cap-1'), dRun($this, 'cap-2', makeClient('B')), dRun($this, 'cap-3', makeClient('C'))];

    expect(dTick()['started'])->toHaveCount(2)
        ->and(dDiscover($runs[2])->status)->toBe('queued');
    // The cap counts running steps, so the next tick waits too.
    expect(dTick()['started'])->toBe([]);
});

it('runs one tick at a time', function (): void {
    dRun($this);
    $other = secondConnection();
    $other->select('select pg_advisory_lock(?)', [StartReadySteps::LOCK]);
    try {
        expect(dTick()['status'])->toBe('busy')->and($this->agent->starts)->toBe([]);
    } finally {
        $other->select('select pg_advisory_unlock(?)', [StartReadySteps::LOCK]);
        $other->disconnect();
    }
});

it('runs the tick from the queued job', function (): void {
    $run = dRun($this);

    app()->call([new DispatchReadySteps, 'handle']);

    expect(dDiscover($run)->status)->toBe('running');
});

it('is scheduled every five seconds', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($e) => str_contains((string) $e->description, 'dispatch-ready-steps'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('* * * * *')
        ->and($events->first()->repeatSeconds)->toBe(5);
});
