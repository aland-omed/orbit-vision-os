<?php

declare(strict_types=1);

use App\Modules\Costs\Application\RecordCost;
use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Policy\Application\BillableExecutionPolicy;
use App\Modules\Policy\Application\CheckBudget;
use App\Modules\Policy\Application\EnforceStepBudget;
use App\Modules\Policy\Application\ExecutionReservations;
use App\Modules\Policy\Domain\BudgetExceeded;
use App\Modules\Policy\Infrastructure\ExecutionReservation;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\InterruptAgentStep;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\StepSession;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->client = makeClient('Reservation client');
    $this->run = asOwner(fn () => WorkflowRun::query()->create([
        'client_id' => $this->client->id, 'definition_key' => 'budget_repair', 'status' => 'running',
        'budget_usd' => '20', 'idempotency_key' => (string) Str::uuid7(),
    ]));
    $this->step = asOwner(fn () => RunStep::query()->create([
        'run_id' => $this->run->id, 'key' => 'work', 'role_key' => 'researcher', 'status' => 'queued',
    ]));
});

it('keeps each same-row execution reservation and makes repeated admission idempotent', function (): void {
    $budget = app(EnforceStepBudget::class);
    expect($budget->startIfWithinBudget($this->step, Usd::of('3')))->toBeTrue()
        ->and($budget->startIfWithinBudget($this->step, Usd::of('3')))->toBeTrue();
    asOwner(fn () => $this->step->refresh()->update(['status' => 'queued']));
    expect($budget->startIfWithinBudget($this->step, Usd::of('4')))->toBeTrue();
    expect(asOwner(fn () => ExecutionReservation::query()->count()))->toBe(2);
    asOwner(fn () => app(CheckBudget::class)->assertStepFits($this->step, Usd::of('13')));
    expect(fn () => app(CheckBudget::class)->assertStepFits($this->step, Usd::of('13.01')))->toThrow(BudgetExceeded::class);
});

it('settles an older late report without releasing a new start', function (): void {
    $budget = app(EnforceStepBudget::class);
    $budget->startIfWithinBudget($this->step, Usd::of('3'));
    asOwner(function (): void {
        $step = $this->step->refresh();
        StepSession::remember($step, 'old-execution');
        $step->update(['status' => 'queued']);
    });
    $budget->startIfWithinBudget($this->step, Usd::of('4'));
    asOwner(fn () => app(ExecutionReservations::class)->settleStep($this->step->refresh(), 'old-execution', 'estimated'));
    asOwner(function (): void {
        expect(ExecutionReservation::query()->where('start_count', 1)->value('released_at'))->not->toBeNull()
            ->and(ExecutionReservation::query()->where('start_count', 2)->value('released_at'))->toBeNull();
    });
});

it('counts ledger and the remaining reservation once for the matching execution', function (): void {
    app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('5'));
    asOwner(fn () => StepSession::remember($this->step->refresh(), 'known-session'));
    app(RecordCost::class)->handle(new CostEntry(
        provider: 'anthropic', model: 'test-model', operation: 'agent.step', usdEstimate: Usd::of('2'),
        idempotencyKey: "step:{$this->step->id}:session:known-session:model:test-model", stepId: $this->step->id,
    ));
    asOwner(function (): void {
        $total = app(ExecutionReservations::class)->committed('true', [], 'true', []);
        expect((string) $total)->toBe('5.000000');
    });
});

it('shares the agency ceiling between a Director turn and workflows', function (): void {
    config(['orbit.budgets.agency_monthly_usd' => '5']);
    app(ExecutionReservations::class)->reserveDirector((string) Str::uuid7(), Usd::of('3'));
    expect(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('2.01')))->toBeFalse();
});

it('retains unknown Director liability after interruption and settles only a known report', function (): void {
    config(['orbit.budgets.agency_monthly_usd' => '5']);
    $id = (string) Str::uuid7();
    $r = app(ExecutionReservations::class);
    $r->reserveDirector($id, Usd::of('3'));
    $r->settleDirector($id, 'unknown');
    expect(fn () => app(CheckBudget::class)->assertAgencyFits(Usd::of('2.01')))->toThrow(BudgetExceeded::class);
    $r->settleDirector($id, 'estimated');
    app(CheckBudget::class)->assertAgencyFits(Usd::of('5'));
    $r->settleDirector($id, 'unknown'); // stale unknown report must not reopen a settled reserve
    expect(asOwner(fn () => ExecutionReservation::query()->sole()->getAttribute('released_at')))->not->toBeNull();
});

it('takes the shared agency lock before admitting a workflow', function (): void {
    $holder = secondConnection();
    $holder->beginTransaction();
    $holder->select('select pg_advisory_xact_lock(hashtext(?))', ['budget:agency']);
    DB::statement("set lock_timeout = '150ms'");
    try {
        expect(fn () => app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('1')))->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $holder->rollBack();
        $holder->disconnect();
        DB::statement('reset lock_timeout');
    }
});

it('requires explicit opt-in separately for each billed provider', function (): void {
    config(['orbit.billing.providers.anthropic' => false, 'orbit.billing.providers.openai' => false]);
    expect(fn () => app(BillableExecutionPolicy::class)->assertEnabled('anthropic'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(BillableExecutionPolicy::class)->assertEnabled('openai'))->toThrow(InvalidArgumentException::class)
        ->and(app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('1')))->toBeFalse()
        ->and(asOwner(fn () => ExecutionReservation::query()->count()))->toBe(0);
});

it('isolates reservation metadata with both model scope and forced row security', function (): void {
    app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('1'));
    $other = makeClient('Other client');
    app(DatabaseScope::class)->runAsClient(ClientId::fromString($other->id), function (): void {
        expect(ExecutionReservation::query()->count())->toBe(0)
            ->and(DB::table('execution_reservations')->count())->toBe(0);
    });
});

it('installs the reservation before a simultaneous no-start cancellation can release it', function (): void {
    RunStep::updated(function (RunStep $step): void {
        static $released = false;
        if (! $released && $step->wasChanged('status') && $step->status === 'running') {
            $released = true;
            app(ExecutionReservations::class)->releaseUnstarted($step);
        }
    });
    app(EnforceStepBudget::class)->startIfWithinBudget($this->step, Usd::of('2'));
    expect(asOwner(fn () => ExecutionReservation::query()->whereNull('released_at')->count()))->toBe(0)
        ->and(asOwner(fn () => ExecutionReservation::query()->sole()->getAttribute('accounting_status')))->toBe('not_incurred');
});

it('releases only the exact tombstoned start after a replacement was admitted', function (): void {
    $budget = app(EnforceStepBudget::class);
    $budget->startIfWithinBudget($this->step, Usd::of('3'));
    asOwner(fn () => $this->step->refresh()->update(['status' => 'queued']));
    $budget->startIfWithinBudget($this->step, Usd::of('4'));
    $job = new InterruptAgentStep($this->step->id, 1);
    $job->handle(fakeAgent(), app(DatabaseScope::class));
    asOwner(function (): void {
        expect(ExecutionReservation::query()->where('start_count', 1)->value('accounting_status'))->toBe('not_incurred')
            ->and(ExecutionReservation::query()->where('start_count', 2)->value('released_at'))->toBeNull()
            ->and($this->step->refresh()->reservation_released_at)->toBeNull();
    });
});
