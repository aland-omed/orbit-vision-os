<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Creative\Infrastructure\CodexWorkerClient;
use App\Modules\Creative\Infrastructure\TemplatesRepo;
use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Policy\Application\BillableExecutionPolicy;
use App\Modules\Policy\Application\CheckBudget;
use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Policy\Domain\BudgetExceeded;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * The life of one template task after it is queued (docs/API-CONTRACTS.md E.2):
 *
 *   admission (billing opt-in, budgets) -> worktree at base_commit -> fixtures before -> Codex worker ->
 *   verify the diff (allowed paths only) -> commit on the task branch -> fixtures after -> succeeded | needs_review
 *
 * Every refusal or failure ends in `failed` with a code and leaves no diff and no version. The task never
 * touches `main`. Codex never commits: this class does, after checking what changed.
 */
final class RunTemplateTask
{
    private const MAX_FILE_BYTES = 262_144;

    private const MAX_FILES = 40;

    private const MAX_DIFF_BYTES = 204_800;

    public function __construct(
        private readonly TemplatesRepo $repo,
        private readonly CodexWorkerClient $worker,
        private readonly SyncTemplates $fixtures,
        private readonly BillableExecutionPolicy $billing,
        private readonly CheckBudget $budget,
        private readonly CodexCost $cost,
        private readonly TemplateTaskEvents $events,
        private readonly DatabaseScope $scope,
        private readonly EmergencyStop $stop,
    ) {}

    public function handle(string $taskId): void
    {
        $this->scope->runAsOwner(function () use ($taskId): void {
            $task = TemplateTask::query()->find($taskId);
            if ($task === null || $this->heldByStop($task) || ! $this->claim($task)) {
                return;
            }
            try {
                $this->run($task->refresh());
            } catch (Throwable $e) {
                Log::error('template task crashed', ['task_id' => $task->id, 'exception' => $e::class, 'code' => (string) $e->getCode()]);
                $this->fail($task->refresh(), 'internal_error', 'The task crashed ('.$e::class.'); see the structured log.');
            }
        });
    }

    /**
     * H1: Codex is a spender. While the agency or the task's client is paused the task stays `queued` (nothing is
     * claimed, no worker call, no cost) and a `codex.task.paused` event is recorded once.
     */
    private function heldByStop(TemplateTask $task): bool
    {
        if (! in_array($task->status, ['queued', 'running'], true)) {
            return false;
        }
        $active = $this->stop->activeFor($task->client_id);
        if ($active === null) {
            return false;
        }
        $this->events->record($task, EventType::CodexTaskPaused, "Template task {$task->kind} for {$task->template_key} held by the emergency stop", ['reason' => $active === 'system' ? 'ai_paused' : 'client_paused'], name: 'paused');

        return true;
    }

    /** queued -> running; a `running` row is taken over only when its job died (no update for the whole worker timeout). */
    private function claim(TemplateTask $task): bool
    {
        $now = now();
        if ($task->status === 'queued') {
            return TemplateTask::query()->whereKey($task->id)->where('status', 'queued')->update(['status' => 'running', 'started_at' => $now, 'updated_at' => $now]) === 1;
        }
        if ($task->status === 'running') {
            $stale = $now->copy()->subSeconds((int) config('orbit.codex.timeout_seconds') + 60);

            return TemplateTask::query()->whereKey($task->id)->where('status', 'running')->where('updated_at', '<', $stale)->update(['updated_at' => $now]) === 1;
        }

        return false;
    }

    private function run(TemplateTask $task): void
    {
        try {
            $this->billing->assertEnabled('codex');
        } catch (InvalidArgumentException) {
            $this->fail($task, 'not_configured', 'Codex Template Studio is unavailable: enable native subscriptions or explicitly authorize API execution. Nothing ran and no diff exists.', testMode: true);

            return;
        }
        $estimate = Usd::of((string) config('orbit.codex.task_estimate_usd'));
        try {
            $this->budget->assertAgencyFits($estimate);
            $this->assertClientFits($task, $estimate);
        } catch (BudgetExceeded $e) {
            $this->fail($task, 'budget_exceeded', $e->getMessage());

            return;
        }
        $this->events->record($task, EventType::CodexTaskStarted, "Template task {$task->kind} started for {$task->template_key}", ['base_commit' => $task->base_commit]);

        $lock = Cache::lock('templates-repo', 120);
        $worktree = $lock->block(30, fn (): string => $this->repo->createWorktree($task->id, $task->base_commit));

        if ($task->before_report === null && $this->repo->fileExistsAt($task->base_commit, "templates/{$task->template_key}/template.json")) {
            $before = $this->fixtures->fixtureOutcome($task->template_key, $task->base_commit);
            $task->forceFill(['before_report' => $this->report($task->base_commit, $before)])->save();
        }

        // The stop may have been set while the worktree and fixtures ran: re-read it right before the spend.
        if ($this->stop->activeFor($task->client_id) !== null) {
            $task->forceFill(['status' => 'queued', 'started_at' => null])->save();
            $this->heldByStop($task);
            $this->repo->removeWorktree($task->id);

            return;
        }
        $answer = $this->worker->start($task->id, [
            'task_id' => $task->id, 'kind' => $task->kind, 'template_key' => $task->template_key, 'base_commit' => $task->base_commit,
            'workdir' => ".worktrees/{$task->id}", 'spec' => $task->spec,
        ] + ($task->screenshot_path === null || ! $task->getAttribute('screenshot_allowed') ? [] : ['screenshot_path' => Storage::disk('local')->path($task->screenshot_path)]));

        if ($answer['unreachable']) {
            $this->fail($task, 'worker_unreachable', 'The Codex worker did not answer. Nothing ran.');

            return;
        }
        $body = $answer['body'];
        if ($answer['status'] === 409 && ($body['error']['code'] ?? null) === 'in_progress') {
            // The worker still runs this task (our job died): keep it running; the recovery sweep asks again.
            $task->forceFill(['updated_at' => now()])->save();

            return;
        }
        if ($answer['status'] !== 200 || ($body['ok'] ?? false) !== true || ! is_array($body['data'] ?? null)) {
            $code = (string) ($body['error']['code'] ?? 'http_'.$answer['status']);
            $detail = (string) ($body['error']['message'] ?? 'The worker refused the task.');
            $this->fail($task, $code === 'not_configured' ? 'not_configured' : 'worker_failed', mb_substr("{$code}: {$detail}", 0, 500), testMode: $code === 'not_configured');

            return;
        }

        /** @var array<string, mixed> $data */
        $data = $body['data'];
        $usage = is_array($data['usage'] ?? null) ? array_map('intval', $data['usage']) : null;
        $task->forceFill([
            'model' => is_string($data['model'] ?? null) ? $data['model'] : null,
            'thread_id' => is_string($data['thread_id'] ?? null) ? $data['thread_id'] : null,
            'usage' => $usage,
        ])->save();
        if ($usage !== null) {
            $this->cost->handle($task, $usage, (string) ($task->model ?? 'codex'));
        }

        if (($data['status'] ?? '') === 'failed') {
            $error = (string) ($data['error'] ?? 'The Codex turn failed.');
            $this->fail($task->refresh(), $error === 'deadline' ? 'deadline' : 'worker_failed', mb_substr($error, 0, 500), source: EventSource::CodexSdk);

            return;
        }
        if (($data['status'] ?? '') !== 'completed' || ! is_array($data['output'] ?? null)) {
            $this->fail($task->refresh(), 'output_invalid', mb_substr((string) ($data['error'] ?? 'The Codex output did not match the schema.'), 0, 500), source: EventSource::CodexSdk);

            return;
        }
        /** @var array<string, mixed> $output */
        $output = $data['output'];
        $task->forceFill(['output' => $output])->save();

        $this->verifyAndCommit($task->refresh(), $worktree, $output);
    }

    /**
     * Review M5: `workspace-write` limits what Codex writes, not what it reads (docs/LIMITATIONS.md), and its only way out
     * is the text it produces. A diff line or output that mentions an env file, a secret-shaped string, a path outside
     * `templates/<key>/` or the host's private storage fails the task. Returns the kind of finding, never the text.
     */
    public static function sensitiveContent(string $text, string $key): ?string
    {
        $patterns = [
            'env_file' => '#(?<![A-Za-z0-9])\.env(\.[A-Za-z0-9_-]+)?(?![A-Za-z0-9_])#',
            'secret' => '#(sk-[A-Za-z0-9_-]{16,}|-----BEGIN [A-Z ]*PRIVATE KEY-----|(APP_KEY|ORBIT_[A-Z_]*(SECRET|TOKEN|KEY)|[A-Z_]*API_KEY)\s*[=:]\s*\S{6,}|eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.)#',
            'outside_templates' => '#(\.\./|/Users/|/home/|/etc/(passwd|hosts)|storage/app|~/|services/(agent|render)/)#',
        ];
        foreach ($patterns as $kind => $re) {
            if (preg_match($re, $text) === 1) {
                return $kind;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $output */
    private function verifyAndCommit(TemplateTask $task, string $worktree, array $output): void
    {
        $key = $task->template_key;
        $leak = self::sensitiveContent((string) json_encode($output, JSON_UNESCAPED_SLASHES), $key);
        if ($leak !== null) {
            $this->fail($task, 'sensitive_content', "The Codex output mentions {$leak} content (an env file, a secret or a path outside templates/{$key}/). The task was discarded and nothing was stored.", source: EventSource::CodexSdk);

            return;
        }
        $allowed = '#^templates/'.preg_quote($key, '#').'/(template\.html|template\.css|template\.json|params\.schema\.json|fixture\.json|fixtures/(ckb|ar|en)\.json)$#';
        $changed = $this->repo->changedPaths($worktree);
        $outside = array_values(array_filter($changed, static fn (string $p): bool => preg_match($allowed, $p) !== 1));
        if ($outside !== []) {
            $this->fail($task, 'disallowed_paths', 'Codex changed files outside templates/'.$key.'/: '.implode(', ', array_slice($outside, 0, 5)).'. The task was discarded.', source: EventSource::CodexSdk);

            return;
        }
        if ($changed === []) {
            if ($task->kind === 'lint') {
                $this->finish($task, ['status' => 'succeeded', 'head_commit' => $task->base_commit, 'files_changed' => [], 'diff' => '', 'review_reason' => null]);
                $this->events->record($task, EventType::CodexTaskCompleted, "Lint of {$key} found nothing to change", ['files_changed' => []], EventSource::CodexSdk);

                return;
            }
            $this->fail($task, 'no_changes', 'Codex reported success but changed no file. No diff exists.', source: EventSource::CodexSdk);

            return;
        }

        $head = $this->repo->commit($worktree, $changed, "Template task {$task->id}: {$task->kind} {$key}", 'Orbit Template Studio', 'studio@orbit.test');
        $files = $this->repo->changedFiles($task->base_commit, $head);
        $paths = array_map(static fn (array $f): string => $f['path'], $files);
        foreach ($files as $f) {
            if ($f['status'] === 'D' || ($f['mode'] !== '100644' && $f['status'] !== 'D') || preg_match($allowed, $f['path']) !== 1 || $this->repo->blobSize($head, $f['path']) > self::MAX_FILE_BYTES) {
                $this->fail($task, 'disallowed_paths', "A change is not allowed: {$f['path']} (deleted, not a regular file, or over 256 KB). The task was discarded.", source: EventSource::CodexSdk);

                return;
            }
        }
        if (count($files) > self::MAX_FILES) {
            $this->fail($task, 'disallowed_paths', 'Codex changed more than '.self::MAX_FILES.' files. The task was discarded.', source: EventSource::CodexSdk);

            return;
        }

        $diff = $this->repo->diff($task->base_commit, $head, "templates/{$key}");
        $addedLines = implode("\n", array_filter(explode("\n", $diff), static fn (string $l): bool => str_starts_with($l, '+') && ! str_starts_with($l, '+++')));
        if (($leak = self::sensitiveContent($addedLines, $key)) !== null) {
            $this->fail($task, 'sensitive_content', "The Codex diff adds {$leak} content (an env file, a secret or a path outside templates/{$key}/). The task was discarded and nothing was stored.", source: EventSource::CodexSdk);

            return;
        }
        $truncated = strlen($diff) > self::MAX_DIFF_BYTES;
        if ($truncated) {
            $diff = mb_strcut($diff, 0, self::MAX_DIFF_BYTES);
        }
        foreach ($paths as $p) {
            $this->events->record($task, EventType::CodexFileChanged, "Template task changed {$p}", ['path' => $p], name: $p);
        }

        $after = $this->fixtures->fixtureOutcome($key, $head);
        [$status, $reason] = $this->classify($after, $output, $paths);
        $this->finish($task, [
            'status' => $status, 'review_reason' => $reason, 'head_commit' => $head, 'files_changed' => $paths,
            'diff' => $diff, 'diff_truncated' => $truncated, 'after_report' => $this->report($head, $after),
        ]);
        $this->events->record($task, EventType::CodexTaskCompleted, "Template task {$task->kind} for {$key}: {$status}", ['files_changed' => $paths, 'fixture_status' => $after['fixture_status'], 'usage' => $task->usage], EventSource::CodexSdk);
    }

    /**
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $output
     * @param  list<string>  $paths
     * @return array{0: string, 1: string|null}
     */
    private function classify(array $after, array $output, array $paths): array
    {
        if ($after['fixture_status'] !== 'pass') {
            return ['needs_review', self::onlyGoldenFailures($after) ? 'golden_review' : 'fixtures_failing'];
        }
        $claimed = array_map(static fn (mixed $p): string => (string) $p, (array) ($output['files_changed'] ?? []));
        sort($claimed);
        $actual = $paths;
        sort($actual);
        if ($claimed !== $actual) {
            return ['needs_review', 'output_mismatch'];
        }
        if ((array) ($output['risks'] ?? []) !== []) {
            return ['needs_review', 'risks_reported'];
        }

        return ['succeeded', null];
    }

    /**
     * True when every failing fixture failed on its golden alone: the renders are sound (text intact, own fonts,
     * glyphs covered, no warnings) but there is no golden or it differs. Only a human may accept those renders.
     *
     * @param  array<string, mixed>  $outcome
     */
    public static function onlyGoldenFailures(array $outcome): bool
    {
        if ($outcome['fixture_status'] !== 'fail') {
            return false;
        }
        $failing = 0;
        foreach ((array) ($outcome['fixture_report']['results'] ?? []) as $r) {
            if (($r['status'] ?? '') === 'pass') {
                continue;
            }
            $failing++;
            $failures = (array) ($r['failures'] ?? []);
            $goldenOnly = $failures !== [] && count(array_filter($failures, static fn (mixed $f): bool => is_string($f) && (str_starts_with($f, 'no golden') || str_starts_with($f, 'golden differs')))) === count($failures);
            $sound = ($r['slot_integrity']['equal'] ?? false) === true && ($r['fonts']['custom_only'] ?? false) === true
                && (array) ($r['glyphs']['missing'] ?? ['x']) === [] && (array) ($r['warnings'] ?? ['x']) === [] && ($r['image'] ?? false) === true;
            if (! $goldenOnly || ! $sound) {
                return false;
            }
        }

        return $failing > 0;
    }

    /**
     * @param  array<string, mixed>  $outcome
     * @return array<string, mixed>
     */
    private function report(string $commit, array $outcome): array
    {
        return [
            'commit' => $commit, 'status' => $outcome['fixture_status'], 'passed' => $outcome['fixtures_passed'], 'total' => $outcome['fixtures_total'],
            'chromium' => $outcome['fixture_report']['chromium'] ?? null, 'error' => $outcome['fixture_report']['error'] ?? null,
            'results' => $outcome['fixture_report']['results'] ?? [],
        ];
    }

    /** @param array<string, mixed> $attributes */
    private function finish(TemplateTask $task, array $attributes): void
    {
        $task->forceFill($attributes + ['finished_at' => now()])->save();
    }

    private function fail(TemplateTask $task, string $code, string $detail, bool $testMode = false, EventSource $source = EventSource::Laravel): void
    {
        $task->forceFill([
            'status' => 'failed', 'failure_code' => $code, 'failure_detail' => $detail, 'test_mode' => $testMode,
            'finished_at' => now(), 'head_commit' => null, 'files_changed' => null, 'diff' => null,
        ])->save();
        try {
            $this->repo->removeWorktree($task->id);
        } catch (Throwable $e) {
            Log::warning('template task worktree cleanup failed', ['task_id' => $task->id, 'exception' => $e::class]);
        }
        $this->events->record($task, EventType::CodexTaskFailed, "Template task {$task->kind} for {$task->template_key} failed: {$code}", ['code' => $code, 'test_mode' => $testMode], $source);
    }

    private function assertClientFits(TemplateTask $task, Usd $estimate): void
    {
        if ($task->client_id === null) {
            return;
        }
        $client = Client::query()->find($task->client_id);
        if ($client === null) {
            return;
        }
        $local = now()->toImmutable()->setTimezone($client->timezone);
        $spent = Usd::of((string) (DB::table('cost_ledger')->where('client_id', $client->id)
            ->where('occurred_at', '>=', $local->startOfMonth()->utc()->toIso8601ZuluString())
            ->where('occurred_at', '<', $local->startOfMonth()->addMonth()->utc()->toIso8601ZuluString())->sum('usd_estimate')));
        $limit = Usd::of((string) ($client->monthly_ai_budget_usd ?? config('orbit.budgets.client_monthly_usd')));
        if ($spent->plus($estimate)->greaterThan($limit)) {
            throw new BudgetExceeded('client_month', $limit, $spent, $estimate);
        }
    }
}
