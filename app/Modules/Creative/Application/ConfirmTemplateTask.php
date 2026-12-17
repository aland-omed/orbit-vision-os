<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Creative\Domain\TemplateTaskRefused;
use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Creative\Jobs\RunTemplateTaskJob;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Support\Facades\DB;

/**
 * The owner's confirmation of an agent-created template task (p8.security M6): `awaiting_owner` -> `queued`, and
 * only then is the Codex job dispatched. `send_screenshot` is the owner's explicit choice to let Codex see the
 * composed client graphic; without it Codex gets the finding and the brand kit only.
 * Idempotent: a confirmed task stays as it is.
 */
final readonly class ConfirmTemplateTask
{
    public function __construct(private DatabaseScope $scope, private EmergencyStop $stop) {}

    public function handle(string $taskId, User $user, bool $sendScreenshot): TemplateTask
    {
        return $this->scope->runAsOwner(fn (): TemplateTask => DB::transaction(function () use ($taskId, $user, $sendScreenshot): TemplateTask {
            $task = TemplateTask::query()->lockForUpdate()->find($taskId) ?? throw new TemplateTaskRefused('not_found', 404, 'No such template task.');
            if ($task->status !== 'awaiting_owner') {
                if ($task->origin === 'agent' && $task->decided_by !== null) {
                    return $task;
                }
                throw new TemplateTaskRefused('not_confirmable', 409, "A {$task->status} task is not waiting for confirmation.");
            }
            if ($this->stop->activeFor($task->client_id) !== null) {
                throw new TemplateTaskRefused('ai_paused', 409, 'The emergency stop is on; confirm the task after the owner resumes.');
            }
            $task->forceFill([
                'status' => 'queued', 'decided_by' => $user->id, 'decided_at' => now(),
                'screenshot_allowed' => $sendScreenshot && $task->screenshot_path !== null,
            ])->save();
            RunTemplateTaskJob::dispatch($task->id)->afterCommit();

            return $task;
        }));
    }
}
