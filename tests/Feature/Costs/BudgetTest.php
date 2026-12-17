<?php

declare(strict_types=1);

use App\Modules\Costs\Application\RecordCost;
use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Policy\Application\CheckBudget;
use App\Modules\Policy\Application\EnforceStepBudget;
use App\Modules\Policy\Domain\BudgetExceeded;
use App\Modules\Workflows\Application\BlockStep;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\StepSession;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->client = makeClient('Client A');
    $this->run = asOwner(fn () => WorkflowRun::query()->create([
        'client_id' => $this->client->id, 'definition_key' => 'w2_research', 'status' => 'running',
        'budget_usd' => '8.00', 'idempotency_key' => (string) Str::uuid7(),
    ]));
    $this->step = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'discover', 'role_key' => 'researcher', 'status' => 'queued']));
});

function spend(object $t, string $usd, ?CarbonImmutable $at = null, ?string $stepId = null): void
{
    app(RecordCost::class)->handle(new CostEntry(
        provider: 'anthropic', model: 'claude-sonnet-5-5', operation: 'agent.step', usdEstimate: Usd::of($usd),
        idempotencyKey: 'test:'.Str::uuid7(), stepId: $stepId ?? $t->step->id, occurredAt: $at,
    ));
}

it('lets a step start when it fits the run budget, including exactly at the limit', function (): void {
    spend($this, '5.00');

    app(CheckBudget::class)->assertStepFits($this->step, Usd::of('3.00'));
    expect(true)->toBeTrue();
});

it('refuses a step that could push the run over budget', function (): void {
    spend($this, '5.00');

    expect(fn () => app(CheckBudget::class)->assertStepFits($this->step, Usd::of('3.01')))
        ->toThrow(fn (BudgetExceeded $e) => expect([$e->scope, (string) $e->limit, (string) $e->spent, (string) $e->requested])
            ->toBe(['run', '8.000000', '5.000000', '3.010000']));
});

it('refuses a step that could push the client over its monthly budget', function (): void {
    asOwner(fn () => $this->client->update(['monthly_ai_budget_usd' => '20.00']));
    $other = asOwner(fn () => WorkflowRun::query()->create([
        'client_id' => $this->client->id, 'definition_key' => 'w3_plan', 'status' => 'completed', 'budget_usd' => '50', 'idempotency_key' => (string) Str::uuid7(),
    ]));
    $otherStep = asOwner(fn () => RunStep::query()->create(['run_id' => $other->id, 'key' => 'plan', 'role_key' => 'strategist', 'status' => 'completed']));
    spend($this, '18.50', stepId: $otherStep->id);

    expect(fn () => app(CheckBudget::class)->assertStepFits($this->step, Usd::of('2.00')))
        ->toThrow(fn (BudgetExceeded $e) => expect([$e->scope, (string) $e->limit, (string) $e->spent])->toBe(['client_month', '20.000000', '18.500000']));
});

it('uses the configured default when the client has no monthly budget', function (): void {
    config(['orbit.budgets.client_monthly_usd' => '1.00']);

    expect(fn () => app(CheckBudget::class)->assertStepFits($this->step, Usd::of('1.50')))
        ->toThrow(fn (BudgetExceeded $e) => expect($e->scope)->toBe('client_month'));
});

it('counts the month in the client timezone', function (): void {
    asOwner(fn () => $this->client->update(['monthly_ai_budget_usd' => '10.00', 'timezone' => 'Asia/Baghdad']));
    $big = asOwner(fn () => WorkflowRun::query()->create([
        'client_id' => $this->client->id, 'definition_key' => 'w3_plan', 'status' => 'completed', 'budget_usd' => '50', 'idempotency_key' => (string) Str::uuid7(),
    ]));
    $bigStep = asOwner(fn () => RunStep::query()->create(['run_id' => $big->id, 'key' => 'plan', 'role_key' => 'strategist', 'status' => 'completed']));
    // 21:30 UTC on 31 October is 00:30 on 1 November in Baghdad (UTC+3): November spend.
    spend($this, '9.00', CarbonImmutable::parse('2026-10-31T21:30:00Z'), $bigStep->id);
    // 20:30 UTC on 31 October is still October in Baghdad: not counted.
    spend($this, '30.00', CarbonImmutable::parse('2026-10-31T20:30:00Z'), $bigStep->id);

    $november = CarbonImmutable::parse('2026-11-15T12:00:00Z');
    app(CheckBudget::class)->assertStepFits($this->step, Usd::of('1.00'), $november);
    expect(fn () => app(CheckBudget::class)->assertStepFits($this->step, Usd::of('1.01'), $november))->toThrow(BudgetExceeded::class);
});

it('checks only the run budget for agency-wide runs', function (): void {
    $agency = asOwner(fn () => WorkflowRun::query()->create([
        'client_id' => null, 'definition_key' => 'w10_radar', 'status' => 'running', 'budget_usd' => '4.00', 'idempotency_key' => (string) Str::uuid7(),
    ]));
    $step = asOwner(fn () => RunStep::query()->create(['run_id' => $agency->id, 'key' => 'scan', 'role_key' => 'researcher', 'status' => 'queued']));

    app(CheckBudget::class)->assertStepFits($step, Usd::of('4.00'));
    expect(fn () => app(CheckBudget::class)->assertStepFits($step, Usd::of('4.01')))->toThrow(BudgetExceeded::class);
});

function queuedStep(object $t, string $key, ?WorkflowRun $run = null): RunStep
{
    return asOwner(fn () => RunStep::query()->create(['run_id' => ($run ?? $t->run)->id, 'key' => $key, 'role_key' => 'researcher', 'status' => 'queued']));
}

it('starts a step that fits, recording its reservation', function (): void {
    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('3.00'), Usd::of('1.50')))->toBeTrue();

    $step = asOwner(fn () => RunStep::query()->find($this->step->id));
    expect([$step?->status, $step?->max_budget_usd, $step?->image_budget_usd])->toBe(['running', '3.000000', '1.500000'])
        ->and($step?->started_at)->not->toBeNull()
        ->and(asOwner(fn () => Blocker::query()->count()))->toBe(0);
});

it('counts running steps\' reservations, so parallel steps cannot overspend a run', function (): void {
    $second = queuedStep($this, 'audience');

    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('5.00')))->toBeTrue()
        ->and(app(EnforceStepBudget::class)->startIfWithinBudget($second, Usd::of('5.00')))->toBeFalse();

    $blocker = asOwner(fn () => Blocker::query()->sole());
    expect($blocker->detail)->toBe(['scope' => 'run', 'limit_usd' => '8.000000', 'spent_usd' => '5.000000', 'requested_usd' => '5.000000']);
});

it('releases a reservation as the step spends it', function (): void {
    app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('5.00'));
    asOwner(fn () => StepSession::remember($this->step->refresh(), 'budget-session'));
    app(RecordCost::class)->handle(new CostEntry(
        provider: 'anthropic', model: 'test-model', operation: 'agent.step', usdEstimate: Usd::of('1'),
        idempotencyKey: "step:{$this->step->id}:session:budget-session:model:test-model", stepId: $this->step->id,
    )); // the running execution spent 1 of its 5: reserved 4, committed 5

    $second = queuedStep($this, 'audience');
    expect(app(EnforceStepBudget::class)->startIfWithinBudget($second, Usd::of('3.00')))->toBeTrue();
});

it('counts reservations of other runs against the client month', function (): void {
    asOwner(fn () => $this->client->update(['monthly_ai_budget_usd' => '10.00']));
    $otherRun = asOwner(fn () => WorkflowRun::query()->create([
        'client_id' => $this->client->id, 'definition_key' => 'w5_concept', 'status' => 'running', 'budget_usd' => '10', 'idempotency_key' => (string) Str::uuid7(),
    ]));
    app(EnforceStepBudget::class)->startIfWithinBudget(queuedStep($this, 'concepts', $otherRun), Usd::of('6.00'));

    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('5.00')))->toBeFalse()
        ->and(asOwner(fn () => Blocker::query()->sole()->detail['scope']))->toBe('client_month');
});

it('preserves an earlier unknown reservation when the same row restarts', function (): void {
    // The step ran (reservation 6 of the 8 budget), was blocked, and the owner re-queued it.
    app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('6.00'));
    asOwner(fn () => RunStep::query()->whereKey($this->step->id)->update(['status' => 'queued']));

    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('6.00')))->toBeFalse();
});

it('carries unresolved liabilities into the next client month', function (): void {
    asOwner(fn () => $this->client->update(['monthly_ai_budget_usd' => '10.00']));
    $old = asOwner(fn () => WorkflowRun::query()->create([
        'client_id' => $this->client->id, 'definition_key' => 'w5_concept', 'status' => 'running', 'budget_usd' => '50', 'idempotency_key' => (string) Str::uuid7(),
    ]));
    asOwner(fn () => RunStep::query()->create([
        'run_id' => $old->id, 'key' => 'concepts', 'role_key' => 'creative_director', 'status' => 'interrupted',
        'max_budget_usd' => '9.000000', 'started_at' => '2026-10-20T10:00:00Z',
    ]));

    $november = CarbonImmutable::parse('2026-11-15T12:00:00Z');
    expect(fn () => app(CheckBudget::class)->assertStepFits($this->step, Usd::of('5.00'), $november))->toThrow(BudgetExceeded::class);
    expect(fn () => app(CheckBudget::class)->assertStepFits($this->step, Usd::of('5.00'), CarbonImmutable::parse('2026-10-25T12:00:00Z')))
        ->toThrow(BudgetExceeded::class);
});

it('includes the image budget in the step ceiling', function (): void {
    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('7.00'), Usd::of('1.50')))->toBeFalse();
});

it('starts under the run budget lock, so a concurrent start waits', function (): void {
    $holder = secondConnection();
    $holder->beginTransaction();
    $holder->select('select pg_advisory_xact_lock(hashtext(?))', ["budget:run:{$this->run->id}"]);
    DB::statement("set lock_timeout = '150ms'");
    try {
        expect(fn () => app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('1.00')))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $holder->rollBack();
        $holder->disconnect();
        DB::statement('reset lock_timeout');
    }
});

it('is safe to run twice: starting an already started step with the same reservation is a no-op', function (): void {
    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('2.00')))->toBeTrue()
        ->and(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('2.00')))->toBeTrue()
        ->and(fn () => app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('3.00')))->toThrow(LogicException::class);
});

it('reads ledger and reservations in one statement, so a cost committing in between cannot be missed', function (): void {
    app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('1.00'));
    DB::enableQueryLog();
    app(CheckBudget::class)->assertStepFits($this->step, Usd::of('1.00'));
    $budgetQueries = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q) => str_contains($q, 'cost_ledger'));
    DB::disableQueryLog();

    expect($budgetQueries)->toHaveCount(3); // one snapshot each for run, agency month and client month
    foreach ($budgetQueries as $q) {
        expect($q)->toContain('from cost_ledger l')->toContain('from run_steps s');
    }
});

it('blocks with reason policy when a configured limit is out of range', function (): void {
    config(['orbit.budgets.client_monthly_usd' => '2000000']);

    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('1.00')))->toBeFalse()
        ->and(asOwner(fn () => Blocker::query()->sole()->reason_code))->toBe('policy');
});

it('blocks with reason policy when the budget cannot be evaluated', function (): void {
    config(['orbit.budgets.client_monthly_usd' => '1,000']);

    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('1.00')))->toBeFalse()
        ->and(asOwner(fn () => Blocker::query()->sole()->reason_code))->toBe('policy');
});

it('starts only queued steps and never blocks finished ones', function (): void {
    asOwner(fn () => RunStep::query()->whereKey($this->step->id)->update(['status' => 'completed']));

    expect(fn () => app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('1.00')))->toThrow(LogicException::class, 'cannot move from completed to running');
    expect(fn () => app(BlockStep::class)->handle($this->step, 'budget', 'x'))->toThrow(LogicException::class, 'cannot be blocked');
});

it('blocks the step, records a blocker and a step.blocked event when the budget would be exceeded', function (): void {
    spend($this, '7.50');

    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('1.00')))->toBeFalse();
    asOwner(fn () => RunStep::query()->whereKey($this->step->id)->update(['status' => 'queued'])); // owner re-queues without raising the budget
    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('1.00')))->toBeFalse(); // one open blocker

    asOwner(function (): void {
        expect(RunStep::query()->find($this->step->id)?->status)->toBe('blocked');
        $blocker = Blocker::query()->sole();
        expect([$blocker->reason_code, $blocker->client_id, $blocker->detail])->toBe(['budget', $this->client->id, [
            'scope' => 'run', 'limit_usd' => '8.000000', 'spent_usd' => '7.500000', 'requested_usd' => '1.000000',
        ]]);
        $event = Event::query()->where('type', 'step.blocked')->sole(); // one event for one open blocker
        expect([$event->step_id, $event->role_key, $event->client_id, $event->payload['reason_code'], $event->payload['blocker_id']])
            ->toBe([$this->step->id, 'researcher', $this->client->id, 'budget', $blocker->id]);
    });
});
