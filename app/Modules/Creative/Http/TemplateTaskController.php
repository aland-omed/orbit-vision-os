<?php

declare(strict_types=1);

namespace App\Modules\Creative\Http;

use App\Modules\Creative\Application\ConfirmTemplateTask;
use App\Modules\Creative\Application\CreateTemplateTask;
use App\Modules\Creative\Application\MergeTemplateTask;
use App\Modules\Creative\Application\RejectTemplateTask;
use App\Modules\Creative\Domain\TemplateTaskRefused;
use App\Modules\Creative\Infrastructure\CodexWorkerClient;
use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Creative\Infrastructure\TemplateVersion;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/** Template Studio tasks (docs/API-CONTRACTS.md E.2). Reads need `view-office`; create, merge and reject `approve-creative`. */
final class TemplateTaskController
{
    /**
     * `approve-creative` is also held by the client viewer (for the portal's review packs). Template tasks are agency
     * work, so a client viewer is refused here (p8.security role-matrix finding).
     */
    private function authorizeStaff(): void
    {
        Gate::authorize(Permission::ApproveCreative->value);
        if (request()->user()?->role_rbac === Role::ClientViewer) {
            abort(403);
        }
    }

    public function index(Request $request, CodexWorkerClient $worker): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $limit = max(1, min(100, (int) $request->query('limit', 50)));
        $q = TemplateTask::query()->orderByDesc('created_at')->orderByDesc('id')->limit($limit);
        $status = $request->query('status');
        if (is_string($status) && $status !== '') {
            $q->where('status', $status);
        }
        $costs = Gate::allows(Permission::ViewCosts->value);

        return ApiResponse::ok([
            'tasks' => $q->get()->map(fn (TemplateTask $t): array => $this->summary($t, $costs))->all(),
            'worker' => $worker->readiness(),
        ]);
    }

    public function show(string $task): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $row = TemplateTask::query()->find($task);
        if ($row === null) {
            return ApiResponse::error('not_found', 'No such template task.', 404);
        }
        $costs = Gate::allows(Permission::ViewCosts->value);
        $events = Event::query()->where('payload->task_id', $row->id)->orderBy('seq')->limit(100)->get()
            ->map(fn (Event $e): array => ['seq' => $e->seq, 'type' => $e->type, 'summary' => $e->summary, 'occurred_at' => $e->occurred_at->toIso8601String()])->all();

        return ApiResponse::ok(['task' => $this->summary($row, $costs) + [
            'spec' => $row->spec,
            'diff' => $row->diff,
            'diff_truncated' => $row->diff_truncated,
            'output' => $row->output,
            'before' => $this->side($row->before_report),
            'after' => $this->side($row->after_report),
            'events' => $events,
        ]]);
    }

    public function store(Request $request, CreateTemplateTask $create): JsonResponse
    {
        $this->authorizeStaff();
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || preg_match('/^[A-Za-z0-9:._-]{8,120}$/', $key) !== 1) {
            return ApiResponse::error('invalid_input', 'Provide a stable Idempotency-Key of 8 to 120 safe characters.', 422);
        }
        $v = Validator::make($request->all(), [
            'kind' => ['required', 'in:build,repair,variant,lint'],
            'template_key' => ['required', 'regex:/^[a-z0-9_]{3,64}$/'],
            'client_id' => ['nullable', 'uuid'],
            'template_kind' => ['nullable', 'in:feed_post,carousel_cover,carousel_slide,story,reel_cover'],
            'instruction' => ['nullable', 'string', 'max:1500'],
            'source_key' => ['nullable', 'regex:/^[a-z0-9_]{3,64}$/'],
            'finding' => ['nullable', 'array'],
            'finding.summary' => ['required_with:finding', 'string', 'max:500'],
            'finding.detail' => ['nullable', 'string', 'max:2000'],
            'finding.locale' => ['nullable', 'in:ckb,ar,en'],
            'finding.size' => ['nullable', 'regex:/^[0-9]{2,4}x[0-9]{2,4}$/'],
            'finding.severity' => ['nullable', 'in:low,medium,high'],
            'screenshot' => ['nullable', 'file', 'max:5120', 'mimetypes:image/png,image/jpeg'],
        ]);
        if ($v->fails()) {
            return ApiResponse::error('invalid_input', (string) $v->errors()->first(), 422);
        }
        $in = $v->validated();
        $in['finding'] = isset($in['finding']) ? array_intersect_key($in['finding'], array_flip(['summary', 'detail', 'locale', 'size', 'severity'])) : null;
        $file = $request->file('screenshot');
        $bytes = $file === null ? null : (string) file_get_contents($file->getRealPath());
        try {
            $user = $request->user();
            $result = $create->handle($key, $user?->getAuthIdentifier() === null ? null : (string) $user->getAuthIdentifier(), $in, $bytes);
        } catch (TemplateTaskRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }

        return ApiResponse::ok(['task' => $this->summary($result['task'], Gate::allows(Permission::ViewCosts->value))], $result['created'] ? 201 : 200);
    }

    public function merge(Request $request, string $task, MergeTemplateTask $merge): JsonResponse
    {
        $this->authorizeStaff();
        $user = $request->user();
        if (! $user instanceof User) {
            return ApiResponse::error('unauthenticated', 'Sign in first.', 401);
        }
        try {
            $row = $merge->handle($task, $user, $request->boolean('accept_goldens'));
        } catch (TemplateTaskRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }

        return ApiResponse::ok(['task' => $this->summary($row, Gate::allows(Permission::ViewCosts->value))]);
    }

    /** The owner releases an agent-created task to Codex (M6). Owner only: `control-ai` is held by the owner role alone. */
    public function confirm(Request $request, string $task, ConfirmTemplateTask $confirm): JsonResponse
    {
        Gate::authorize(Permission::ControlAi->value);
        $user = $request->user();
        if (! $user instanceof User) {
            return ApiResponse::error('unauthenticated', 'Sign in first.', 401);
        }
        try {
            $row = $confirm->handle($task, $user, $request->boolean('send_screenshot'));
        } catch (TemplateTaskRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }

        return ApiResponse::ok(['task' => $this->summary($row, Gate::allows(Permission::ViewCosts->value))]);
    }

    public function reject(Request $request, string $task, RejectTemplateTask $reject): JsonResponse
    {
        $this->authorizeStaff();
        $user = $request->user();
        if (! $user instanceof User) {
            return ApiResponse::error('unauthenticated', 'Sign in first.', 401);
        }
        $reason = $request->input('reason');
        try {
            $row = $reject->handle($task, $user, is_string($reason) ? $reason : null);
        } catch (TemplateTaskRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }

        return ApiResponse::ok(['task' => $this->summary($row, Gate::allows(Permission::ViewCosts->value))]);
    }

    public function image(string $task, string $side, string $locale, string $size): Response
    {
        Gate::authorize(Permission::ViewOffice->value);
        $row = TemplateTask::query()->find($task);
        $report = $row === null ? null : ($side === 'before' ? $row->before_report : $row->after_report);
        if ($row === null || ! is_array($report)) {
            return ApiResponse::error('not_found', 'No such render.', 404);
        }
        $stored = false;
        foreach ((array) ($report['results'] ?? []) as $r) {
            $stored = $stored || (($r['locale'] ?? null) === $locale && ($r['size'] ?? null) === $size && ($r['image'] ?? false) === true);
        }
        $path = TemplateVersion::imagePath($row->template_key, (string) ($report['commit'] ?? ''), $locale, $size);
        if (! $stored || ! Storage::disk('local')->exists($path)) {
            return ApiResponse::error('not_found', 'No render is stored for this fixture.', 404);
        }

        return new Response(Storage::disk('local')->get($path), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** @return array<string, mixed> */
    private function summary(TemplateTask $t, bool $costs): array
    {
        return [
            'id' => $t->id,
            'kind' => $t->kind,
            'origin' => $t->origin,
            'status' => $t->status,
            'template_key' => $t->template_key,
            'template_kind' => $t->template_kind,
            'client_id' => $t->client_id,
            'template_id' => $t->template_id,
            'base_commit' => $t->base_commit,
            'head_commit' => $t->head_commit,
            'branch' => $t->branch,
            'review_reason' => $t->review_reason,
            'failure_code' => $t->failure_code,
            'failure_detail' => $t->failure_detail,
            'test_mode' => $t->test_mode,
            'files_changed' => $t->files_changed ?? [],
            'model' => $t->model,
            'usage' => $t->usage,
            'accounting_status' => $t->accounting_status,
            'usd_estimate' => $costs ? $t->usd_estimate : null,
            'before_status' => $t->before_report['status'] ?? null,
            'after_status' => $t->after_report['status'] ?? null,
            'merged_version_id' => $t->merged_version_id,
            'created_at' => $t->created_at->toIso8601String(),
            'started_at' => $t->started_at?->toIso8601String(),
            'finished_at' => $t->finished_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $report
     * @return array<string, mixed>|null
     */
    private function side(?array $report): ?array
    {
        if ($report === null) {
            return null;
        }

        return [
            'commit' => $report['commit'] ?? null,
            'status' => $report['status'] ?? 'error',
            'passed' => $report['passed'] ?? 0,
            'total' => $report['total'] ?? 0,
            'error' => $report['error'] ?? null,
            'results' => array_map(static fn (array $r): array => [
                'locale' => $r['locale'] ?? '', 'size' => $r['size'] ?? '', 'status' => $r['status'] ?? 'fail',
                'failures' => $r['failures'] ?? [], 'warnings' => $r['warnings'] ?? [],
                'golden_status' => $r['golden']['status'] ?? 'missing', 'image' => (bool) ($r['image'] ?? false),
            ], array_values(array_filter((array) ($report['results'] ?? []), 'is_array'))),
        ];
    }
}
