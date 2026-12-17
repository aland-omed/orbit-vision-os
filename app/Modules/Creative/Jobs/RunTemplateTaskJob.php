<?php

declare(strict_types=1);

namespace App\Modules\Creative\Jobs;

use App\Modules\Creative\Application\RunTemplateTask;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Runs one template task. Safe to run twice: RunTemplateTask claims the row, and the worker answers a repeat from its saved result. */
final class RunTemplateTaskJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly string $taskId) {}

    /** @return list<object> One Codex thread at a time (docs/LIMITATIONS.md: 1 Codex thread on 16 GB). */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('codex-template-task'))->releaseAfter(30)->expireAfter(1900)];
    }

    public function handle(RunTemplateTask $run): void
    {
        $run->handle($this->taskId);
    }
}
