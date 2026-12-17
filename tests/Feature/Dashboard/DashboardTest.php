<?php

declare(strict_types=1);

use App\Modules\Costs\Application\RecordCost;
use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Events\Application\GetDashboardCounters;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function dashUser(Role $role = Role::Owner): User
{
    return asOwner(fn () => User::factory()->role($role)->create());
}

it('reports real counters and marks the ones without data as not available', function (): void {
    $a = makeClient('Client A');
    asOwner(fn () => $a->update(['monthly_ai_budget_usd' => '40.00']));
    makeClient('Client B'); // default budget 100
    $run = makeRun($a);
    $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 's', 'role_key' => 'researcher', 'status' => 'running']));
    foreach ([['2026-11-02T08:00:00Z', '0.25'], ['2026-11-01T22:30:00Z', '0.50'], ['2026-11-01T20:30:00Z', '1.00']] as [$at, $usd]) {
        app(RecordCost::class)->handle(new CostEntry(provider: 'anthropic', model: 'm', operation: 'agent.step', usdEstimate: Usd::of($usd), idempotencyKey: 'dash:'.Str::uuid7(), stepId: $step->id, occurredAt: CarbonImmutable::parse($at)));
    }

    // 2026-11-02 12:00 in Baghdad; "today" starts 2026-11-01T21:00Z.
    $c = asOwner(fn () => app(GetDashboardCounters::class)->handle(CarbonImmutable::parse('2026-11-02T09:00:00Z')));

    expect($c['runs_active'])->toBe(['available' => true, 'value' => 1])
        ->and($c['ai_spend'])->toBe(['available' => true, 'today_usd' => '0.750000', 'month_usd' => '1.750000', 'month_budget_usd' => '140.000000', 'estimate' => true])
        ->and($c['approvals_waiting'])->toBe(['available' => true, 'value' => 0]) // p1.approval; counted in ApprovalsTest
        ->and($c['production_load'])->toMatchArray(['available' => false, 'delivered_by' => 'p4.producer'])
        ->and($c['ai_paused'])->toBeFalse();
});

it('serves counters to roles that may view the office only', function (Role $role, int $status): void {
    $this->actingAs(dashUser($role))->getJson('/api/v1/dashboard/counters')->assertStatus($status);
})->with([[Role::Owner, 200], [Role::Producer, 200], [Role::Editor, 403], [Role::ClientViewer, 403]]);

it('pauses and resumes AI with one event per change', function (): void {
    $owner = dashUser();

    $this->actingAs($owner)->postJson('/api/v1/system/pause')->assertOk()->assertJsonPath('data.ai_paused', true);
    $this->actingAs($owner)->postJson('/api/v1/system/pause')->assertOk(); // already paused: no new event
    $this->actingAs($owner)->getJson('/api/v1/dashboard/counters')->assertJsonPath('data.ai_paused', true);
    $this->actingAs($owner)->postJson('/api/v1/system/resume')->assertOk()->assertJsonPath('data.ai_paused', false);

    expect(asOwner(fn () => Event::query()->orderBy('seq')->get(['type', 'actor', 'source'])->map(fn ($e) => [$e->type->value, $e->actor, $e->source->value])->all()))->toBe([
        ['system.ai_paused', "user:{$owner->id}", 'human'],
        ['system.ai_resumed', "user:{$owner->id}", 'human'],
    ]);
});

it('lets only the owner pause AI', function (): void {
    $this->actingAs(dashUser(Role::Producer))->postJson('/api/v1/system/pause')->assertForbidden();
});

it('reports AI spend as not available when a configured budget is not a valid amount', function (): void {
    makeClient('Client A');
    config(['orbit.budgets.client_monthly_usd' => 'lots']);

    $c = asOwner(fn () => app(GetDashboardCounters::class)->handle(CarbonImmutable::parse('2026-11-02T09:00:00Z')));

    expect($c['ai_spend'])->toMatchArray(['available' => false])
        ->and($c['runs_active']['available'])->toBeTrue();
});

it('gives pause control to the owner role only', function (Role $role, bool $allowed): void {
    expect($role->can(Permission::ControlAi))->toBe($allowed);
})->with([[Role::Owner, true], [Role::Producer, false], [Role::Videographer, false], [Role::Editor, false], [Role::ClientViewer, false]]);
