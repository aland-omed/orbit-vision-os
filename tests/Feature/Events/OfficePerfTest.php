<?php

declare(strict_types=1);

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Testing\Console\PerfSeedCommand;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** p8.perf regression tests: the snapshot and backfill query shape, which the 50,000-event measurements depend on. */
function perfStep(string $runId, string $role, string $status): RunStep
{
    return asOwner(fn () => RunStep::query()->create(['run_id' => $runId, 'key' => $role.'-'.Str::random(6), 'role_key' => $role, 'status' => $status]));
}

function perfEvent(string $runId, string $stepId, string $role): int
{
    return app(RecordEvent::class)->handle(new EventData(
        type: EventType::ToolInvoked, actor: "role:{$role}", summary: 'tool', source: EventSource::AgentSdkHook, runId: $runId, stepId: $stepId, roleKey: $role,
    ))->seq;
}

/** @return int number of SQL statements the callback ran */
function perfQueryCount(Closure $callback): int
{
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    $callback();

    return $count;
}

it('reports since_seq as the newest event over all active steps of a role, ignoring other roles and steps', function (): void {
    $run = makeRun(makeClient('Perf A'));
    $one = perfStep($run->id, 'researcher', 'running');
    $two = perfStep($run->id, 'researcher', 'running');
    $other = perfStep($run->id, 'writer', 'running');
    $done = perfStep($run->id, 'researcher', 'completed');
    perfEvent($run->id, $one->id, 'researcher');
    $newest = perfEvent($run->id, $two->id, 'researcher');
    $writerSeq = perfEvent($run->id, $other->id, 'writer');
    perfEvent($run->id, $done->id, 'researcher'); // a finished step's newer event must not count for the working role... it is not an active step
    $user = asOwner(fn () => User::factory()->role(Role::Owner)->create());

    $roles = collect($this->actingAs($user)->getJson('/api/v1/office/snapshot')->assertOk()->json('data.roles'))->keyBy('key');

    expect($roles['researcher']['since_seq'])->toBe($newest)
        ->and($roles['researcher']['active_steps'])->toBe(2)
        ->and($roles['writer']['since_seq'])->toBe($writerSeq)
        ->and($roles['designer']['since_seq'])->toBeNull();
});

it('runs the same number of queries for the snapshot however many active steps and events exist', function (): void {
    $user = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $run = makeRun(makeClient('Perf B'));
    $first = perfStep($run->id, 'researcher', 'running');
    perfEvent($run->id, $first->id, 'researcher');
    $this->actingAs($user)->getJson('/api/v1/office/snapshot')->assertOk(); // warm the session and scope queries
    $small = perfQueryCount(fn () => $this->actingAs($user)->getJson('/api/v1/office/snapshot')->assertOk());

    foreach (['writer', 'strategist', 'designer', 'reviewer', 'localizer', 'researcher'] as $role) {
        $step = perfStep(makeRun(makeClient('Perf '.$role))->id, $role, 'running');
        foreach (range(1, 5) as $_) {
            perfEvent($run->id, $step->id, $role);
        }
    }
    $large = perfQueryCount(fn () => $this->actingAs($user)->getJson('/api/v1/office/snapshot')->assertOk());

    expect($large)->toBe($small);
});

it('backfills events with one events query per page, not one per row', function (): void {
    $user = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $run = makeRun(makeClient('Perf C'));
    $step = perfStep($run->id, 'writer', 'running');
    foreach (range(1, 40) as $_) {
        perfEvent($run->id, $step->id, 'writer');
    }
    $eventQueries = 0;
    DB::listen(function ($q) use (&$eventQueries): void {
        if (str_contains($q->sql, 'from "events"')) {
            $eventQueries++;
        }
    });

    $res = $this->actingAs($user)->getJson('/api/v1/office/events?after=0&limit=40')->assertOk();

    expect($res->json('data.events'))->toHaveCount(40)->and($eventQueries)->toBe(1);
});

it('allows the perf seeder on orbit_perf only', function (): void {
    expect(PerfSeedCommand::allowedDatabase('orbit_perf'))->toBeTrue()
        ->and(PerfSeedCommand::allowedDatabase('orbit'))->toBeFalse()
        ->and(PerfSeedCommand::allowedDatabase('orbit_testing'))->toBeFalse()
        ->and(PerfSeedCommand::allowedDatabase('orbit_testing_f'))->toBeFalse()
        ->and(PerfSeedCommand::allowedDatabase('orbit_perf_backup'))->toBeFalse();

    $this->artisan('orbit:perf:seed')->expectsOutputToContain('Refused')->assertFailed();
    $this->artisan('orbit:perf:token')->expectsOutputToContain('Refused')->assertFailed();
    $this->artisan('orbit:perf:explain')->expectsOutputToContain('Refused')->assertFailed();
    $this->artisan('orbit:perf:queue')->expectsOutputToContain('Refused')->assertFailed();
});
