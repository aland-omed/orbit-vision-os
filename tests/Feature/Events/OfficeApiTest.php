<?php

declare(strict_types=1);

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Str;

function officeUser(Role $role = Role::Owner): User
{
    return asOwner(fn () => User::factory()->role($role)->create());
}

function record(EventType $type, string $summary, ?string $role = null, ?CarbonImmutable $at = null): int
{
    return app(RecordEvent::class)->handle(new EventData(
        type: $type,
        actor: $role ? "role:{$role}" : 'system',
        summary: $summary,
        source: EventSource::Laravel,
        roleKey: $role,
        occurredAt: $at,
    ))->seq;
}

it('records 100 events and backfills from seq 50 in order', function (): void {
    $seqs = [];
    foreach (range(1, 100) as $i) {
        $seqs[] = record(EventType::SystemAiPaused, "event {$i}");
    }
    $fifty = $seqs[49];

    $res = $this->actingAs(officeUser())->getJson("/api/v1/office/events?after={$fifty}")->assertOk();

    $returned = array_column($res->json('data.events'), 'seq');
    expect($returned)->toBe(array_slice($seqs, 50))
        ->and($res->json('data.events.0.summary'))->toBe('event 51')
        ->and($res->json('data.last_seq'))->toBe($seqs[99])
        ->and($res->json('data.has_more'))->toBeFalse();
});

it('pages with limit and has_more, and replays a time window', function (): void {
    $base = CarbonImmutable::parse('2026-11-01T10:00:00Z');
    foreach (range(0, 9) as $i) {
        record(EventType::SystemAiPaused, "e{$i}", at: $base->addMinutes($i));
    }
    $user = officeUser();

    $page = $this->actingAs($user)->getJson('/api/v1/office/events?limit=4')->assertOk();
    expect($page->json('data.events'))->toHaveCount(4)->and($page->json('data.has_more'))->toBeTrue();

    $next = $this->actingAs($user)->getJson('/api/v1/office/events?limit=4&after='.$page->json('data.last_seq'))->assertOk();
    expect($next->json('data.events.0.summary'))->toBe('e4');

    $window = $this->actingAs($user)->getJson('/api/v1/office/events?from=2026-11-01T10:03:00Z&to=2026-11-01T10:06:00Z')->assertOk();
    expect(array_column($window->json('data.events'), 'summary'))->toBe(['e3', 'e4', 'e5']);
});

function step(WorkflowRun $run, string $role, string $status): RunStep
{
    return asOwner(fn () => RunStep::query()->create([
        'run_id' => $run->id, 'key' => $role.'-'.Str::random(6), 'role_key' => $role, 'status' => $status,
    ]));
}

it('derives role state from active steps, not from the latest event', function (): void {
    $a = makeRun(makeClient('Client A'));
    $b = makeRun(makeClient('Client B'));
    step($a, 'researcher', 'completed');
    $working = step($b, 'researcher', 'running');   // concurrent step for another client
    step($a, 'writer', 'blocked');
    step($a, 'strategist', 'queued');
    $cancelled = asOwner(fn () => WorkflowRun::query()->create([
        'client_id' => $a->client_id, 'definition_key' => 'w2_research', 'status' => 'cancelled', 'budget_usd' => '1', 'idempotency_key' => (string) Str::uuid7(),
    ]));
    step($cancelled, 'designer', 'running');           // step of a cancelled run
    $seq = app(RecordEvent::class)->handle(new EventData(
        type: EventType::ToolInvoked, actor: 'role:researcher', summary: 'tool', source: EventSource::AgentSdkHook,
        runId: $b->id, stepId: $working->id, roleKey: 'researcher',
    ))->seq;
    record(EventType::StepCompleted, 'late completion of another step', 'researcher'); // newer event, no active step

    $res = $this->actingAs(officeUser())->getJson('/api/v1/office/snapshot')->assertOk();
    $roles = collect($res->json('data.roles'))->keyBy('key');

    expect([$roles['researcher']['state'], $roles['researcher']['active_steps'], $roles['researcher']['since_seq']])->toBe(['working', 1, $seq])
        ->and($roles['writer']['state'])->toBe('blocked')
        ->and($roles['strategist']['state'])->toBe('queued')
        ->and($roles['designer']['state'])->toBe('idle')
        ->and($roles['reviewer']['state'])->toBe('idle')
        ->and($roles)->toHaveCount(12)
        ->and($res->json('data.last_seq'))->toBeGreaterThan($seq)
        ->and($res->json('data.pending_approvals'))->toBe([]);
});

it('shows a failed step as failed until a later attempt replaces it', function (): void {
    $run = makeRun(makeClient('Client A'));
    step($run, 'writer', 'failed');
    $retried = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'copy', 'role_key' => 'localizer', 'status' => 'failed', 'attempt' => 1]));
    asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'copy', 'role_key' => 'localizer', 'status' => 'completed', 'attempt' => 2]));

    $roles = collect($this->actingAs(officeUser())->getJson('/api/v1/office/snapshot')->json('data.roles'))->keyBy('key');
    expect($roles['writer']['state'])->toBe('failed')
        ->and($roles['writer']['active_steps'])->toBe(0)
        ->and($roles['localizer']['state'])->toBe('idle');
});

it('lists active runs in the snapshot', function (): void {
    $run = makeRun(makeClient('Client A'));

    $res = $this->actingAs(officeUser(Role::Producer))->getJson('/api/v1/office/snapshot')->assertOk();
    expect($res->json('data.active_runs.0.id'))->toBe($run->id)
        ->and($res->json('data.active_runs.0.working_steps'))->toBe(0)
        ->and($res->json('data.active_runs.0.current_step'))->toBeNull();
});

it('gives each active run its current step and how many steps are working', function (): void {
    $run = makeRun(makeClient('Client A'));
    asOwner(function () use ($run): void {
        RunStep::query()->create(['run_id' => $run->id, 'key' => 'brief', 'role_key' => 'strategist', 'status' => 'completed']);
        RunStep::query()->create(['run_id' => $run->id, 'key' => 'research', 'role_key' => 'researcher', 'status' => 'running']);
        RunStep::query()->create(['run_id' => $run->id, 'key' => 'copy', 'role_key' => 'writer', 'status' => 'queued']);
    });

    $res = $this->actingAs(officeUser())->getJson('/api/v1/office/snapshot')->assertOk();
    expect($res->json('data.active_runs.0.working_steps'))->toBe(1)
        ->and($res->json('data.active_runs.0.current_step'))->toBe(['key' => 'research', 'role_key' => 'researcher', 'status' => 'running']);

    asOwner(fn () => RunStep::query()->where('key', 'research')->update(['status' => 'completed']));
    $res = $this->actingAs(officeUser())->getJson('/api/v1/office/snapshot')->assertOk();
    expect($res->json('data.active_runs.0.working_steps'))->toBe(0)
        ->and($res->json('data.active_runs.0.current_step'))->toBe(['key' => 'copy', 'role_key' => 'writer', 'status' => 'queued']);
});

it('allows the office only to roles that may view it', function (Role $role, int $status): void {
    $user = officeUser($role);
    $this->actingAs($user)->getJson('/api/v1/office/snapshot')->assertStatus($status);
    $this->actingAs($user)->getJson('/api/v1/office/events')->assertStatus($status);
})->with([
    'owner' => [Role::Owner, 200],
    'producer' => [Role::Producer, 200],
    'videographer' => [Role::Videographer, 403],
    'editor' => [Role::Editor, 403],
    'client viewer' => [Role::ClientViewer, 403],
]);

it('validates backfill parameters', function (): void {
    $this->actingAs(officeUser())->getJson('/api/v1/office/events?after=-1')->assertStatus(422)->assertJsonPath('error.code', 'invalid_input');
    $this->actingAs(officeUser())->getJson('/api/v1/office/events?limit=501')->assertStatus(422);
});

it('authorizes the private office and run channels by permission', function (Role $role, int $status): void {
    // Tests run with the null broadcaster; authorize against the Reverb driver the app uses.
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => '1']);
    Broadcast::purge();
    require base_path('routes/channels.php');
    $user = officeUser($role);
    $this->actingAs($user)->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-office'])->assertStatus($status);
    $this->actingAs($user)->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-run.'.Str::uuid7()])->assertStatus($status);
})->with([
    'owner' => [Role::Owner, 200],
    'editor' => [Role::Editor, 403],
]);

it('picks a blocked step over a queued one as the current step, whatever their timestamps', function (): void {
    $run = makeRun(makeClient('Client A'));
    asOwner(function () use ($run): void {
        RunStep::query()->create(['run_id' => $run->id, 'key' => 'review', 'role_key' => 'quality_reviewer', 'status' => 'blocked', 'created_at' => '2026-11-02 08:00:00']);
        RunStep::query()->create(['run_id' => $run->id, 'key' => 'copy', 'role_key' => 'writer', 'status' => 'queued', 'created_at' => '2026-11-02 08:00:00']);
    });

    $res = $this->actingAs(officeUser())->getJson('/api/v1/office/snapshot')->assertOk();
    expect($res->json('data.active_runs.0.current_step.key'))->toBe('review');
});
