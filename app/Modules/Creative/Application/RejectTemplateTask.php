<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Creative\Domain\TemplateTaskRefused;
use App\Modules\Creative\Infrastructure\TemplatesRepo;
use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Support\Facades\Cache;

/** Discards a task awaiting a decision: its worktree and branch go, the row keeps the diff and renders as the record. */
final readonly class RejectTemplateTask
{
    public function __construct(private TemplatesRepo $repo, private DatabaseScope $scope) {}

    public function handle(string $taskId, User $user, ?string $note): TemplateTask
    {
        return $this->scope->runAsOwner(function () use ($taskId, $user, $note): TemplateTask {
            $task = TemplateTask::query()->find($taskId) ?? throw new TemplateTaskRefused('not_found', 404, 'No such template task.');
            if ($task->status === 'rejected') {
                return $task;
            }
            if (! $task->isOpenForDecision() && $task->status !== 'awaiting_owner') {
                throw new TemplateTaskRefused('not_rejectable', 409, "A {$task->status} task cannot be rejected.");
            }
            Cache::lock('templates-repo', 120)->block(30, fn () => $this->repo->removeWorktree($task->id));
            $task->forceFill(['status' => 'rejected', 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $note === null ? null : mb_substr($note, 0, 500)])->save();

            return $task;
        });
    }
}
