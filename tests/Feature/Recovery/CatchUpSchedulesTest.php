<?php

declare(strict_types=1);

use App\Modules\Workflows\Application\CatchUpSchedules;
use App\Modules\Workflows\Application\RunSchedule;
use App\Modules\Workflows\Domain\ScheduledJob;
use App\Modules\Workflows\Infrastructure\ProofScheduleTick;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\ScheduleRun;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config(['orbit.schedules' => [
        ['key' => 'proof.minutely', 'cron' => '* * * * *', 'job' => ProofScheduleTick::class, 'enabled' => true],
        ['key' => 'proof.hourly', 'cron' => '0 * * * *', 'job' => ProofScheduleTick::class, 'enabled' => true],
        ['key' => 'proof.disabled', 'cron' => '* * * * *', 'job' => ProofScheduleTick::class, 'enabled' => false],
    ], 'app.schedule_timezone' => null, 'app.timezone' => 'UTC']);
});

function at(string $iso): CarbonImmutable
{
    return CarbonImmutable::parse($iso);
}

/** Ages a claim so its retry backoff has passed. */
function ageClaim(string $occurrenceIso): void
{
    DB::update('update schedule_runs set updated_at = now() - interval \'1 hour\' where idempotency_key = ?', ["proof.minutely:{$occurrenceIso}"]);
}

/** A job that fails the first $failures times, then succeeds. */
function flakyJob(int $failures): void
{
    app()->instance(ProofScheduleTick::class, new class($failures) implements ScheduledJob
    {
        public int $calls = 0;

        public function __construct(private int $failures) {}

        public function handle(CarbonImmutable $occurrence): void
        {
            if (++$this->calls <= $this->failures) {
                throw new RuntimeException('job failed');
            }
        }
    });
}

it('runs a one-minute schedule missed ten times exactly once, for its latest occurrence', function (): void {
    CatchUpSchedules::beat(at('2026-11-02T10:00:20Z'));

    $report = app(CatchUpSchedules::class)->handle(at('2026-11-02T10:10:40Z'));

    expect($report[0])->toBe(['key' => 'proof.minutely', 'missed' => 10, 'ran' => '2026-11-02T10:10:00Z', 'retried' => [], 'error' => null])
        ->and($report[1]['ran'])->toBeNull()
        ->and(ScheduleRun::query()->pluck('idempotency_key')->all())->toBe(['proof.minutely:2026-11-02T10:10:00Z'])
        ->and(CatchUpSchedules::lastHeartbeat()?->toIso8601ZuluString())->toBe('2026-11-02T10:10:40Z');
});

it('is the minute runner: each tick runs the current occurrence once, and a sleep collapses to one run', function (): void {
    CatchUpSchedules::beat(at('2026-11-02T09:59:00.400Z'));
    $runner = app(CatchUpSchedules::class);

    $runner->handle(at('2026-11-02T10:00:00.300Z'));
    $runner->handle(at('2026-11-02T10:00:59.900Z')); // a second tick within the same minute does nothing
    $runner->handle(at('2026-11-02T10:01:00.500Z'));
    // The Mac sleeps from 10:01:30 to 10:12:10 while schedule:work stays alive.
    $woke = $runner->handle(at('2026-11-02T10:12:10.000Z'));

    expect(ScheduleRun::query()->where('schedule_key', 'proof.minutely')->orderBy('occurrence_at')->pluck('idempotency_key')->all())->toBe([
        'proof.minutely:2026-11-02T10:00:00Z',
        'proof.minutely:2026-11-02T10:01:00Z',
        'proof.minutely:2026-11-02T10:12:00Z',
    ])->and($woke[0]['missed'])->toBe(11)
        ->and(ScheduleRun::query()->where('schedule_key', 'proof.hourly')->pluck('idempotency_key')->all())->toBe(['proof.hourly:2026-11-02T10:00:00Z']);
});

it('catches up an hourly schedule missed across hours once', function (): void {
    CatchUpSchedules::beat(at('2026-11-02T06:30:00Z'));

    $report = collect(app(CatchUpSchedules::class)->handle(at('2026-11-02T10:15:00Z')))->keyBy('key');

    expect([$report['proof.hourly']['missed'], $report['proof.hourly']['ran']])->toBe([4, '2026-11-02T10:00:00Z']);
});

it('evaluates cron in the scheduler timezone and stores UTC occurrences', function (): void {
    config(['app.schedule_timezone' => 'Asia/Baghdad', 'orbit.schedules' => [
        ['key' => 'daily.nine', 'cron' => '0 9 * * *', 'job' => ProofScheduleTick::class, 'enabled' => true],
    ]]);
    CatchUpSchedules::beat(at('2026-11-02T05:30:00Z'));

    $report = app(CatchUpSchedules::class)->handle(at('2026-11-02T06:00:30Z')); // 09:00:30 in Baghdad

    expect($report[0]['ran'])->toBe('2026-11-02T06:00:00Z');
});

it('never runs a healthy occurrence twice', function (): void {
    expect(app(RunSchedule::class)->handle('proof.minutely', at('2026-11-02T10:10:00Z')))->toBeTrue()
        ->and(app(RunSchedule::class)->handle('proof.minutely', at('2026-11-02T10:10:00Z')))->toBeFalse()
        ->and(ScheduleRun::query()->sole()->attempts)->toBe(1);
});

it('retries a failed occurrence on later runs, up to the attempt limit', function (): void {
    flakyJob(failures: 10);
    CatchUpSchedules::beat(at('2026-11-02T10:00:20Z'));
    $runner = app(CatchUpSchedules::class);

    $first = $runner->handle(at('2026-11-02T10:01:05Z'));
    expect($first[0]['error'])->toBe('job failed')
        ->and(CatchUpSchedules::lastHeartbeat()?->toIso8601ZuluString())->toBe('2026-11-02T10:01:05Z'); // beat still written

    $runner->handle(at('2026-11-02T10:01:10Z')); // within the backoff: no retry yet
    expect(ScheduleRun::query()->where('idempotency_key', 'proof.minutely:2026-11-02T10:01:00Z')->sole()->attempts)->toBe(1);

    foreach (['2026-11-02T10:01:20Z', '2026-11-02T10:01:30Z', '2026-11-02T10:01:40Z'] as $tick) {
        ageClaim('2026-11-02T10:01:00Z');
        $runner->handle(at($tick));
    }

    $row = ScheduleRun::query()->where('idempotency_key', 'proof.minutely:2026-11-02T10:01:00Z')->sole();
    expect([$row->status, $row->attempts])->toBe(['failed', RunSchedule::MAX_ATTEMPTS]);
});

it('succeeds on a retry after one failure', function (): void {
    flakyJob(failures: 1);
    CatchUpSchedules::beat(at('2026-11-02T10:00:20Z'));

    app(CatchUpSchedules::class)->handle(at('2026-11-02T10:01:05Z'));
    ageClaim('2026-11-02T10:01:00Z');
    $second = app(CatchUpSchedules::class)->handle(at('2026-11-02T10:01:40Z'));

    expect($second[0]['retried'])->toBe(['2026-11-02T10:01:00Z'])
        ->and(ScheduleRun::query()->where('idempotency_key', 'proof.minutely:2026-11-02T10:01:00Z')->sole()->status)->toBe('completed');
});

it('skips an older failed occurrence once a newer one has run, instead of running both', function (): void {
    flakyJob(failures: 1);
    CatchUpSchedules::beat(at('2026-11-02T10:00:20Z'));
    app(CatchUpSchedules::class)->handle(at('2026-11-02T10:01:05Z')); // 10:01 fails
    ageClaim('2026-11-02T10:01:00Z');

    $report = app(CatchUpSchedules::class)->handle(at('2026-11-02T10:09:05Z')); // 10:09 runs; 10:01 is superseded

    expect($report[0]['retried'])->toBe([])
        ->and(ScheduleRun::query()->orderBy('occurrence_at')->pluck('status', 'idempotency_key')->all())->toBe([
            'proof.minutely:2026-11-02T10:01:00Z' => 'skipped',
            'proof.minutely:2026-11-02T10:09:00Z' => 'completed',
        ]);
});

it('re-claims an occurrence abandoned while running, after the lease', function (): void {
    DB::table('schedule_runs')->insert([
        'id' => (string) Str::uuid7(), 'schedule_key' => 'proof.minutely', 'occurrence_at' => '2026-11-02 09:00:00Z',
        'status' => 'running', 'idempotency_key' => 'proof.minutely:2026-11-02T09:00:00Z', 'attempts' => 1,
        'created_at' => now()->subMinutes(30), 'updated_at' => now()->subMinutes(RunSchedule::LEASE_MINUTES + 1),
    ]);

    expect(app(RunSchedule::class)->handle('proof.minutely', at('2026-11-02T09:00:00Z')))->toBeTrue();
    $row = ScheduleRun::query()->sole();
    expect([$row->status, $row->attempts])->toBe(['completed', 2]);
});

it('keeps other schedules running when one schedule fails', function (): void {
    config(['orbit.schedules' => [
        ['key' => 'broken', 'cron' => 'not a cron', 'job' => ProofScheduleTick::class, 'enabled' => true],
        ['key' => 'proof.minutely', 'cron' => '* * * * *', 'job' => ProofScheduleTick::class, 'enabled' => true],
    ]]);
    CatchUpSchedules::beat(at('2026-11-02T10:00:20Z'));

    $report = app(CatchUpSchedules::class)->handle(at('2026-11-02T10:01:05Z'));

    expect($report[0]['error'])->not->toBeNull()
        ->and($report[1]['ran'])->toBe('2026-11-02T10:01:00Z');
});

it('does nothing on the very first boot, with no heartbeat yet', function (): void {
    $report = app(CatchUpSchedules::class)->handle(at('2026-11-02T10:10:40Z'));

    expect(array_column($report, 'ran'))->toBe([null, null])
        ->and(ScheduleRun::query()->count())->toBe(0)
        ->and(CatchUpSchedules::lastHeartbeat())->not->toBeNull();
});

it('runs recovery and catch-up from orbit:recover and always succeeds', function (): void {
    CatchUpSchedules::beat(CarbonImmutable::now()->subMinutes(5));
    $run = makeRun(makeClient('Client A'));
    asOwner(fn () => RunStep::query()->create([
        'run_id' => $run->id, 'key' => 'discover', 'role_key' => 'researcher', 'status' => 'running', 'started_at' => now()->subMinutes(10),
    ]));

    $this->artisan('orbit:recover')->expectsOutputToContain('"recovered":["')->assertSuccessful();
    expect(ScheduleRun::query()->where('schedule_key', 'proof.minutely')->count())->toBe(1);
});

it('is scheduled every minute with short overlap locks, next to recovery', function (): void {
    $events = collect(app(Schedule::class)->events())->keyBy(fn ($e) => $e->description);

    foreach (['registered-schedules', 'recover-interrupted-runs'] as $name) {
        expect($events->has($name))->toBeTrue($name)
            ->and($events[$name]->expression)->toBe('* * * * *')
            ->and($events[$name]->withoutOverlapping)->toBeTrue()
            ->and($events[$name]->expiresAt)->toBe(2);
    }
});
