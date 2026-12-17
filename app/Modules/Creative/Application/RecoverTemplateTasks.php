<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Creative\Infrastructure\TemplatesRepo;
use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Creative\Jobs\RunTemplateTaskJob;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;

/**
 * Long-running work survives a restart (docs/PRINCIPLES.md rule 10): a queued task whose job was lost is queued again, a
 * running task whose job died is taken over (the worker answers a repeat from its saved result, so Codex does not
 * run or bill twice), and a task that has been running for three worker timeouts is failed as `deadline`.
 */
final readonly class RecoverTemplateTasks
{
    public function __construct(private DatabaseScope $scope, private TemplatesRepo $repo, private TemplateTaskEvents $events) {}

    public function handle(): int
    {
        return $this->scope->runAsOwner(function (): int {
            $timeout = (int) config('orbit.codex.timeout_seconds');
            $n = 0;
            foreach (TemplateTask::query()->where('status', 'queued')->where('created_at', '<', now()->subMinutes(2))->pluck('id') as $id) {
                RunTemplateTaskJob::dispatch((string) $id);
                $n++;
            }
            foreach (TemplateTask::query()->where('status', 'running')->where('updated_at', '<', now()->subSeconds($timeout + 60))->get() as $task) {
                if ($task->started_at !== null && $task->started_at->lt(now()->subSeconds(3 * $timeout))) {
                    $task->forceFill(['status' => 'failed', 'failure_code' => 'deadline', 'failure_detail' => 'The task ran for three worker timeouts without a result.', 'finished_at' => now()])->save();
                    $this->repo->removeWorktree($task->id);
                    $this->events->record($task, EventType::CodexTaskFailed, "Template task {$task->kind} for {$task->template_key} failed: deadline", ['code' => 'deadline']);

                    continue;
                }
                RunTemplateTaskJob::dispatch($task->id);
                $n++;
            }

            return $n;
        });
    }
}
