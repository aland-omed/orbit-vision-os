<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Workflows\Application\StartReadySteps;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The dispatcher (docs/PROTOCOLS.md section 9): run every 5 s by the scheduler and dispatched after
 * every step completion and run creation. Unique until processing, so a burst of completions
 * queues one more tick rather than many; the tick itself holds a database lock, so two copies never
 * start the same step.
 */
final class DispatchReadySteps implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [1, 5, 15];

    public int $uniqueFor = 30;

    public function handle(StartReadySteps $dispatcher): void
    {
        $report = $dispatcher->handle();
        if ($report['started'] !== [] || $report['blocked'] !== [] || $report['failed'] !== [] || $report['queued'] !== []) {
            Log::info('dispatcher tick', ['msg' => 'dispatcher', ...$report]);
        }
    }

    /** Not step-bound, so there is no blocker to record; the scheduler runs the next tick in 5 s. */
    public function failed(Throwable $e): void
    {
        Log::error('dispatcher tick failed', ['error_class' => $e::class, 'code' => $e->getCode()]);
    }
}
