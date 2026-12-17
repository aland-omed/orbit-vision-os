<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Creative\Domain\TemplateTaskRefused;
use App\Modules\Creative\Infrastructure\RenderServiceClient;
use App\Modules\Creative\Infrastructure\TemplatesRepo;
use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Creative\Infrastructure\TemplateVersion;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The human merge (docs/PRINCIPLES.md section 8): fast-forwards `main` of the templates repository to the task branch,
 * creates the `template_versions` row, and removes the worktree. Nothing else ever changes `main` for a task.
 *
 * `accept_goldens` is the owner's confirmation that the stored renders are right: the render of every fixture
 * that failed only on its golden becomes that fixture's golden in a second commit on the task branch, authored
 * by the approving user, and the fixtures are run again. Goldens are never written by Codex or by a run.
 *
 * Idempotent after a crash: if `main` was already advanced, the fast-forward is a no-op and the rest completes.
 */
final readonly class MergeTemplateTask
{
    public function __construct(
        private TemplatesRepo $repo,
        private SyncTemplates $sync,
        private RenderServiceClient $render,
        private DatabaseScope $scope,
        private EmergencyStop $stop,
    ) {}

    public function handle(string $taskId, User $user, bool $acceptGoldens): TemplateTask
    {
        return $this->scope->runAsOwner(fn (): TemplateTask => Cache::lock('templates-repo', 180)->block(60, fn (): TemplateTask => $this->merge($taskId, $user, $acceptGoldens)));
    }

    private function merge(string $taskId, User $user, bool $acceptGoldens): TemplateTask
    {
        $task = TemplateTask::query()->find($taskId) ?? throw new TemplateTaskRefused('not_found', 404, 'No such template task.');
        if ($task->status === 'merged') {
            return $task;
        }
        if ($this->stop->activeFor($task->client_id) !== null) {
            throw new TemplateTaskRefused('ai_paused', 409, 'The emergency stop is on; no template is merged (it re-runs the fixtures) until the owner resumes.');
        }
        if (! $task->isOpenForDecision() || $task->head_commit === null) {
            throw new TemplateTaskRefused('not_mergeable', 409, "A {$task->status} task cannot be merged.");
        }
        if (($task->files_changed ?? []) === []) {
            throw new TemplateTaskRefused('nothing_to_merge', 422, 'This task changed nothing; there is nothing to merge. Reject it to close it.');
        }
        $key = $task->template_key;
        $head = $task->head_commit;
        $report = (array) $task->after_report;

        $outcome = ['fixture_status' => (string) ($report['status'] ?? 'error'), 'fixture_report' => ['results' => (array) ($report['results'] ?? [])]];
        if ($outcome['fixture_status'] !== 'pass') {
            if (! RunTemplateTask::onlyGoldenFailures($outcome)) {
                throw new TemplateTaskRefused('fixtures_failing', 422, 'The fixtures fail for reasons other than goldens; this branch cannot be merged. Reject it and create a repair task.');
            }
            if (! $acceptGoldens) {
                throw new TemplateTaskRefused('goldens_need_approval', 422, 'The fixtures fail only because their goldens are missing or differ. Inspect the renders, then merge with accept_goldens to store them as the goldens.', ['failing' => count(array_filter($outcome['fixture_report']['results'], static fn (mixed $r): bool => ($r['status'] ?? '') !== 'pass'))]);
            }
            [$head, $report] = $this->acceptGoldens($task, $user, $outcome);
        }

        $current = $this->repo->head();
        if ($current !== $head && ! $this->repo->isAncestor($current, $head)) {
            throw new TemplateTaskRefused('stale_base', 409, 'main moved since this task started; the branch no longer fast-forwards. Create a new task from the current main.');
        }
        if (! $this->repo->isClean()) {
            throw new TemplateTaskRefused('repo_dirty', 409, 'services/templates-repo has uncommitted changes; commit or discard them first.');
        }
        try {
            $listing = $this->render->templates($head);
        } catch (RuntimeException $e) {
            throw new TemplateTaskRefused('render_unavailable', 503, 'The render service could not read the commit, so nothing was merged: '.$e->getMessage());
        }
        $entry = collect($listing['templates'])->firstWhere('key', $key);
        if (! is_array($entry)) {
            throw new TemplateTaskRefused('template_invalid', 422, "The render service does not list {$key} at the branch head.");
        }

        $this->repo->fastForward($head);

        return DB::transaction(function () use ($task, $user, $head, $report, $entry): TemplateTask {
            $template = $this->sync->upsert($entry, $task->client_id);
            $version = TemplateVersion::query()->where('template_id', $template->id)->where('commit_sha', $head)->first()
                ?? TemplateVersion::query()->create([
                    'template_id' => $template->id, 'client_id' => $task->client_id,
                    'version' => ((int) TemplateVersion::query()->where('template_id', $template->id)->max('version')) + 1,
                    'commit_sha' => $head, 'source' => 'codex', 'task_id' => $task->id,
                    'fixture_status' => (string) $report['status'], 'fixtures_passed' => (int) $report['passed'], 'fixtures_total' => (int) $report['total'],
                    'fixture_report' => ['chromium' => $report['chromium'] ?? null, 'results' => $report['results']],
                    'fixture_ran_at' => now(), 'merged_by' => $user->id, 'merged_at' => now(), 'created_at' => now(),
                ]);
            $task->forceFill([
                'status' => 'merged', 'template_id' => $template->id, 'merged_version_id' => $version->id, 'head_commit' => $head,
                'after_report' => $report, 'decided_by' => $user->id, 'decided_at' => now(), 'review_reason' => null,
            ])->save();
            $this->repo->removeWorktree($task->id);

            return $task;
        });
    }

    /**
     * @param  array<string, mixed>  $outcome
     * @return array{0: string, 1: array<string, mixed>} the new branch head and its fixture report
     */
    private function acceptGoldens(TemplateTask $task, User $user, array $outcome): array
    {
        $worktree = $this->repo->worktreePath($task->id);
        if (! is_dir($worktree) || trim($this->repo->git(['rev-parse', 'HEAD'], $worktree)) !== $task->head_commit) {
            throw new TemplateTaskRefused('worktree_missing', 409, 'The task branch is no longer at the recorded head; create a new task.');
        }
        $disk = Storage::disk('local');
        $paths = [];
        foreach ((array) $outcome['fixture_report']['results'] as $r) {
            if (($r['status'] ?? '') === 'pass') {
                continue;
            }
            $image = TemplateVersion::imagePath($task->template_key, (string) $task->head_commit, (string) $r['locale'], (string) $r['size']);
            if (! $disk->exists($image)) {
                throw new TemplateTaskRefused('render_missing', 422, "No stored render for {$r['locale']} {$r['size']}; it cannot become a golden.");
            }
            $rel = "templates/{$task->template_key}/goldens/{$r['locale']}-{$r['size']}.png";
            $abs = "{$worktree}/{$rel}";
            if (! is_dir(dirname($abs))) {
                mkdir(dirname($abs), 0775, true);
            }
            file_put_contents($abs, $disk->get($image));
            $paths[] = $rel;
        }
        $previous = (string) $task->head_commit;
        $new = $this->repo->commit($worktree, $paths, "Accept renders as goldens for {$task->template_key} (task {$task->id}, approved by {$user->name})", $user->name, "user-{$user->id}@orbit.local");
        $after = $this->sync->fixtureOutcome($task->template_key, $new);
        if ($after['fixture_status'] !== 'pass') {
            $this->repo->git(['reset', '--hard', '-q', $previous], $worktree);
            throw new TemplateTaskRefused('fixtures_failing', 422, 'The fixtures still fail with the renders stored as goldens; nothing was merged.');
        }
        $report = [
            'commit' => $new, 'status' => 'pass', 'passed' => $after['fixtures_passed'], 'total' => $after['fixtures_total'],
            'chromium' => $after['fixture_report']['chromium'] ?? null, 'error' => null, 'results' => $after['fixture_report']['results'] ?? [],
        ];
        $task->forceFill(['head_commit' => $new, 'after_report' => $report, 'status' => 'succeeded', 'review_reason' => null])->save();

        return [$new, $report];
    }
}
