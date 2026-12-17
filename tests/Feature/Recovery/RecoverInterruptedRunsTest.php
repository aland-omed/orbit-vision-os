<?php

declare(strict_types=1);

use App\Modules\Costs\Domain\Usd;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Policy\Application\EnforceStepBudget;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Application\RecoverInterruptedRuns;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->now = CarbonImmutable::parse('2026-11-02T10:00:00Z');
    $this->client = makeClient('Client A');
    $this->run = makeRun($this->client);
});

function runningStep(object $t, string $key, ?string $heartbeat, string $started = '2026-11-02T09:50:00Z', int $attempt = 1): RunStep
{
    return asOwner(fn () => RunStep::query()->create([
        'run_id' => $t->run->id, 'key' => $key, 'role_key' => 'researcher', 'status' => 'running', 'attempt' => $attempt,
        'input_hash' => str_repeat('a', 64), 'prompt_version' => 'researcher@1', 'started_at' => $started, 'heartbeat_at' => $heartbeat,
    ]));
}

it('re-queues a step whose heartbeat is older than two minutes and records step.recovered', function (): void {
    $stale = runningStep($this, 'discover', '2026-11-02T09:57:30Z');
    $fresh = runningStep($this, 'audience', '2026-11-02T09:59:30Z');

    $result = app(RecoverInterruptedRuns::class)->handle($this->now);

    asOwner(function () use ($result, $stale, $fresh): void {
        expect($result['recovered'])->toHaveCount(1);
        $old = RunStep::query()->find($stale->id);
        $retry = RunStep::query()->find($result['recovered'][0]);
        expect([$old?->status, $old?->error['reason'] ?? null])->toBe(['interrupted', 'heartbeat_lost'])
            ->and([$retry?->key, $retry?->status, $retry?->attempt, $retry?->input_hash, $retry?->prompt_version, $retry?->client_id])
            ->toBe(['discover', 'queued', 2, str_repeat('a', 64), 'researcher@1', $this->client->id])
            ->and(RunStep::query()->find($fresh->id)?->status)->toBe('running');

        $event = Event::query()->where('type', 'step.recovered')->sole();
        expect([$event->step_id, $event->run_id, $event->role_key, $event->client_id, $event->payload['previous_step_id'], $event->payload['retry_count']])
            ->toBe([$retry?->id, $this->run->id, 'researcher', $this->client->id, $stale->id, 1]);
    });
});

it('treats a step that never beat by its start time', function (): void {
    $never = runningStep($this, 'discover', null, '2026-11-02T09:55:00Z');
    $young = runningStep($this, 'assess', null, '2026-11-02T09:59:00Z');

    $result = app(RecoverInterruptedRuns::class)->handle($this->now);

    expect($result['recovered'])->toHaveCount(1)
        ->and(asOwner(fn () => [RunStep::query()->find($never->id)?->status, RunStep::query()->find($young->id)?->status]))->toBe(['interrupted', 'running']);
});

it('carries dependency edges over to the new attempt', function (): void {
    $upstream = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'intake', 'role_key' => 'account_lead', 'status' => 'completed']));
    $stale = runningStep($this, 'discover', '2026-11-02T09:50:00Z');
    $downstream = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'assess', 'role_key' => 'strategist', 'status' => 'queued']));
    DB::table('step_dependencies')->insert([['step_id' => $stale->id, 'depends_on_step_id' => $upstream->id], ['step_id' => $downstream->id, 'depends_on_step_id' => $stale->id]]);

    $retry = app(RecoverInterruptedRuns::class)->handle($this->now)['recovered'][0];

    expect(DB::table('step_dependencies')->where('step_id', $retry)->pluck('depends_on_step_id')->all())->toBe([$upstream->id])
        ->and(DB::table('step_dependencies')->where('step_id', $downstream->id)->pluck('depends_on_step_id')->all())->toBe([$retry]);
});

it('blocks a step for the owner after the last attempt instead of retrying forever', function (): void {
    $last = runningStep($this, 'discover', '2026-11-02T09:50:00Z', attempt: RecoverInterruptedRuns::MAX_ATTEMPTS);

    $result = app(RecoverInterruptedRuns::class)->handle($this->now);

    asOwner(function () use ($result, $last): void {
        expect($result)->toBe(['recovered' => [], 'exhausted' => [$last->id]])
            ->and(RunStep::query()->find($last->id)?->status)->toBe('blocked')
            ->and(Blocker::query()->sole()->reason_code)->toBe('recovery')
            ->and(Event::query()->where('type', 'step.blocked')->count())->toBe(1)
            ->and(RunStep::query()->count())->toBe(1);
    });
});

it('is safe to run twice', function (): void {
    runningStep($this, 'discover', '2026-11-02T09:50:00Z');

    $first = app(RecoverInterruptedRuns::class)->handle($this->now);
    $second = app(RecoverInterruptedRuns::class)->handle($this->now);

    expect($first['recovered'])->toHaveCount(1)
        ->and($second)->toBe(['recovered' => [], 'exhausted' => []])
        ->and(asOwner(fn () => Event::query()->where('type', 'step.recovered')->count()))->toBe(1);
});

it('keeps an interrupted attempt\'s reservation counting, because its spend is unknown', function (): void {
    $stale = runningStep($this, 'discover', '2026-11-02T09:50:00Z');
    asOwner(fn () => RunStep::query()->whereKey($stale->id)->update(['max_budget_usd' => '5.000000']));
    $retry = app(RecoverInterruptedRuns::class)->handle($this->now)['recovered'][0];

    // Run budget 1.00 (makeRun): 5.00 still reserved by the lost attempt, so the retry cannot start.
    asOwner(fn () => WorkflowRun::query()->whereKey($this->run->id)->update(['budget_usd' => '8.00']));
    $started = app(EnforceStepBudget::class)->startIfWithinBudget(asOwner(fn () => RunStep::query()->findOrFail($retry)), Usd::of('5.00'));
    expect($started)->toBeFalse()
        ->and(asOwner(fn () => Blocker::query()->sole()->detail['spent_usd']))->toBe('5.000000');
});

it('revokes the lost attempt\'s capability tokens', function (): void {
    $stale = runningStep($this, 'discover', '2026-11-02T09:50:00Z');
    $token = app(IssueCapabilityToken::class)->handle(
        ClientId::fromString($this->client->id), 'researcher', [CapabilityScope::GraphRead], $this->run->id, $stale->id,
    );
    app(RecoverInterruptedRuns::class)->handle($this->now);

    $this->withToken($token)->getJson('/internal/v1/clients')->assertUnauthorized();
});

it('answers a late heartbeat from the lost attempt with 409', function (): void {
    $stale = runningStep($this, 'discover', '2026-11-02T09:50:00Z');
    $token = app(IssueCapabilityToken::class)->handle(
        ClientId::fromString($this->client->id), 'researcher', [CapabilityScope::ContextRead], $this->run->id, $stale->id,
    );
    // Recovery revokes tokens; a heartbeat racing it before revocation sees the status instead.
    asOwner(fn () => RunStep::query()->whereKey($stale->id)->update(['status' => 'interrupted']));

    $this->withToken($token)->postJson("/internal/v1/steps/{$stale->id}/heartbeat")->assertStatus(409);
});

it('does not treat an old heartbeat as stale after the step was restarted', function (): void {
    $restarted = runningStep($this, 'discover', heartbeat: '2026-11-02T07:00:00Z', started: '2026-11-02T09:59:30Z');

    expect(app(RecoverInterruptedRuns::class)->handle($this->now)['recovered'])->toBe([])
        ->and(asOwner(fn () => RunStep::query()->find($restarted->id)?->status))->toBe('running');
});

it('records why an exhausted step was blocked', function (): void {
    $last = runningStep($this, 'discover', '2026-11-02T09:50:00Z', attempt: RecoverInterruptedRuns::MAX_ATTEMPTS);
    app(RecoverInterruptedRuns::class)->handle($this->now);

    $step = asOwner(fn () => RunStep::query()->find($last->id));
    expect([$step?->error['reason'] ?? null, $step?->finished_at?->toIso8601ZuluString()])->toBe(['heartbeat_lost', '2026-11-02T10:00:00Z']);
});
