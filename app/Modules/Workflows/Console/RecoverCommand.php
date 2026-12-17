<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Console;

use App\Modules\Workflows\Application\CatchUpSchedules;
use App\Modules\Workflows\Application\RecoverInterruptedRuns;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** `make recover`, and the first thing the scheduler process runs on every boot (Procfile.dev). */
final class RecoverCommand extends Command
{
    protected $signature = 'orbit:recover';

    protected $description = 'Re-queue steps whose agent stopped beating and run missed schedules once';

    /** Always succeeds after logging, so a recovery problem never keeps the scheduler from starting. */
    public function handle(RecoverInterruptedRuns $recover, CatchUpSchedules $catchUp): int
    {
        $report = ['msg' => 'recovery', 'steps' => null, 'schedules' => null, 'errors' => []];
        try {
            $report['steps'] = $recover->handle();
        } catch (Throwable $e) {
            $report['errors'][] = 'steps: '.$e->getMessage();
        }
        try {
            $report['schedules'] = $catchUp->handle();
        } catch (Throwable $e) {
            $report['errors'][] = 'schedules: '.$e->getMessage();
        }
        if ($report['errors'] !== []) {
            Log::error('orbit:recover finished with errors', ['errors' => $report['errors']]);
        }
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
