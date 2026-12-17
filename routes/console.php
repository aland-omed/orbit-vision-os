<?php

declare(strict_types=1);

use App\Modules\Approvals\Application\DirectorApprovalPolicy;
use App\Modules\Approvals\Infrastructure\ProcessDirectorAutonomy;
use App\Modules\Creative\Application\RecoverTemplateTasks;
use App\Modules\Events\Infrastructure\RelayEventBroadcasts;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Workflows\Application\CatchUpSchedules;
use App\Modules\Workflows\Application\RecoverInterruptedRuns;
use App\Modules\Workflows\Application\ResumeOptionalImagery;
use App\Modules\Workflows\Infrastructure\DispatchReadySteps;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

// Outbox sweep: recovers any event whose post-commit broadcast was lost (p0.events).
Schedule::job(new RelayEventBroadcasts)->everyTenSeconds()->withoutOverlapping(2);

// Recovery (p0.recovery). Overlap locks expire after two minutes, so a run killed mid-way
// (kill -9, crash, power loss) cannot silence the task for the default 24 hours.
Schedule::call(fn () => app(RecoverInterruptedRuns::class)->handle())
    ->name('recover-interrupted-runs')->everyMinute()->withoutOverlapping(2);

// The single runner for registered schedules: runs what is due since the last heartbeat (one run
// for any number of missed occurrences, also after the Mac slept), retries failed occurrences,
// and writes the heartbeat.
Schedule::call(fn () => app(CatchUpSchedules::class)->handle())
    ->name('registered-schedules')->everyMinute()->withoutOverlapping(2);

// The workflow dispatcher (p1.workflow_engine_v0): promotes ready steps and starts queued ones.
// Also dispatched after every step completion; the tick holds a database lock, so overlaps are safe.
Schedule::job(new DispatchReadySteps)->name('dispatch-ready-steps')->everyFiveSeconds()->withoutOverlapping(1);

// Template Studio (p3.codex_studio): queued tasks whose job was lost are queued again, running ones whose job died are taken over.
Schedule::call(fn () => app(RecoverTemplateTasks::class)->handle())->name('recover-template-tasks')->everyMinute()->withoutOverlapping(2);

// Publishing (p6.publishing): due publications that passed their gate are sent (or recorded in test mode).
Schedule::command('orbit:publish:due')->name('publish-due')->everyMinute()->withoutOverlapping(2);

// Metrics (p6.metrics): live insights windows that are due (+1, +3, +7, +28 days; stories inside 24 hours).
Schedule::command('orbit:metrics:ingest-due')->name('metrics-ingest-due')->everyFifteenMinutes()->withoutOverlapping(10);

// Standing internal Director policy and lost-callback recovery. No model is called by this tick.
Schedule::job(new ProcessDirectorAutonomy)
    ->name('director-production')->everyMinute()->withoutOverlapping(2);

Artisan::command('orbit:director-autonomy:enable', function (): void {
    $existing = SystemFlag::query()->find('director_autonomy')?->value;
    SystemFlag::query()->updateOrCreate(['key' => 'director_autonomy'], ['value' => [
        'enabled' => true, 'policy' => DirectorApprovalPolicy::VERSION,
        'effective_from' => ($existing['enabled'] ?? false) === true ? ($existing['effective_from'] ?? now()->toISOString()) : now()->toISOString(),
        'owner_grant' => '2026-11-04: internal approvals and automatic continuation',
    ]]);
    $this->info('Director internal approvals and continuation enabled; human and external gates remain unchanged.');
});

Artisan::command('orbit:director-autonomy:disable', function (): void {
    $flag = SystemFlag::query()->find('director_autonomy');
    if ($flag !== null) {
        $flag->update(['value' => array_replace($flag->value, ['enabled' => false])]);
    }
    $this->info('Director automatic approvals and continuation disabled.');
});

Artisan::command('orbit:imagery:resume-optional {run}', function (): void {
    $runId = $this->argument('run');
    if (! is_string($runId) || ! Str::isUuid($runId)) {
        $this->error('A valid run ID is required.');

        return;
    }
    $ids = app(ResumeOptionalImagery::class)->handle($runId);
    $this->info(count($ids).' optional imagery step(s) requeued; image generation remains unavailable.');
});
