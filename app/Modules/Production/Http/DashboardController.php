<?php

declare(strict_types=1);

namespace App\Modules\Production\Http;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Knowledge\Infrastructure\BrandKit;
use App\Modules\Production\Application\AssignmentActions;
use App\Modules\Production\Application\ProductionEvents;
use App\Modules\Production\Application\RouteRevisionRequest;
use App\Modules\Production\Application\UploadFootage;
use App\Modules\Production\Domain\AssignmentRefused;
use App\Modules\Production\Domain\CapacityRefused;
use App\Modules\Production\Infrastructure\AssignmentMessage;
use App\Modules\Production\Infrastructure\FootageAsset;
use App\Modules\Production\Infrastructure\ProductionAssignment;
use App\Modules\Production\Infrastructure\RevisionRequest;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The videographer's and editor's dashboards (docs/API-CONTRACTS.md "Phase 4 dashboards"). Reads run in the user's
 * row-level scope, which shows a videographer or editor only what is theirs; writes check ownership here, then
 * run through MemoryWrites (idempotent, as owner) and the AssignmentActions state rules.
 */
final readonly class DashboardController
{
    public function __construct(
        private MemoryWrites $writes, private DatabaseScope $scope, private AssignmentActions $actions,
        private UploadFootage $upload, private RouteRevisionRequest $revisions, private ProductionEvents $events,
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize(Permission::ProductionDashboards->value);
        $data = $request->validate(['status' => ['sometimes', Rule::in(['assigned', 'accepted', 'date_proposed', 'blocked', 'in_progress', 'submitted', 'done', 'cancelled'])]]);
        $rows = ProductionAssignment::query()->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))->orderBy('scheduled_on')->orderBy('id')->limit(200)->get();
        $names = $this->scope->runAsOwner(fn () => Client::query()->whereIn('id', $rows->pluck('client_id')->unique()->all())->pluck('name', 'id')->all());

        return ApiResponse::ok(['assignments' => $rows->map(fn (ProductionAssignment $a): array => [
            'id' => $a->id, 'client_id' => $a->client_id, 'client_name' => $names[$a->client_id] ?? null, 'kind' => $a->kind, 'title' => $a->title, 'status' => $a->status,
            'scheduled_on' => $a->scheduledOn(), 'due_on' => $a->dueOn(), 'effort_hours' => (float) $a->effort_hours, 'has_brief' => $a->brief_artifact_id !== null,
        ])->all()]);
    }

    public function show(Request $request, string $assignment): JsonResponse
    {
        $a = $this->visible($request, $assignment);
        $view = $this->scope->runAsOwner(function () use ($a): array {
            $brief = $a->brief_artifact_id === null ? null : Artifact::query()->find($a->brief_artifact_id);
            $content = $brief instanceof Artifact ? $brief->content : null;
            $out = [
                'assignment' => AssignmentView::row($a), 'client_name' => Client::query()->find($a->client_id)?->name,
                'brief' => $content === null ? null : (object) $content,
                'messages' => AssignmentMessage::query()->where('assignment_id', $a->id)->orderBy('created_at')->orderBy('id')->get()->map(fn (AssignmentMessage $m): array => $m->toView())->all(),
                'footage' => FootageAsset::query()->where('assignment_id', $a->id)->orderBy('created_at')->get()->map(fn (FootageAsset $f): array => $f->toView())->all(),
                'revision_requests' => RevisionRequest::query()->where('client_id', $a->client_id)->where('status', '<>', 'closed')->where('subject_id', is_array($content) && is_string($content['script_artifact_id'] ?? null) ? $content['script_artifact_id'] : '00000000-0000-0000-0000-000000000000')->orderBy('created_at')->get()->map(fn (RevisionRequest $r): array => $r->toView())->all(),
                'editor' => null,
            ];
            if ($a->kind === 'edit') {
                $kit = BrandKit::query()->where('client_id', $a->client_id)->where('status', 'approved')->orderByDesc('approved_at')->first();
                $out['editor'] = [
                    'source_footage' => $a->source_assignment_id === null ? [] : FootageAsset::query()->where('assignment_id', $a->source_assignment_id)->orderBy('created_at')->get()->map(fn (FootageAsset $f): array => $f->toView())->all(),
                    'workspace' => (object) $a->workspace,
                    'brand_assets' => $kit === null ? null : ['brand_kit_id' => $kit->getKey(), 'colors' => $kit->getAttribute('colors'), 'typography' => $kit->getAttribute('typography'), 'logo_asset_ids' => $kit->getAttribute('logo_asset_ids'), 'tone' => $kit->getAttribute('tone')],
                    'output_specs' => is_array($content) ? ($content['deliverables'] ?? []) : [],
                ];
            }

            return $out;
        });

        return ApiResponse::ok($view);
    }

    public function accept(Request $request, string $assignment): JsonResponse
    {
        $a = $this->owned($request, $assignment);

        return $this->write($request, $a, 'accept', [], fn (User $u): array => ['assignment' => AssignmentView::row($this->actions->accept($a->id, $u))]);
    }

    public function proposeDate(Request $request, string $assignment): JsonResponse
    {
        $a = $this->owned($request, $assignment);
        $in = $request->validate(['proposed_on' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->write($request, $a, 'propose-date', $in, fn (User $u): array => ['assignment' => AssignmentView::row($this->actions->proposeDate($a->id, $u, $in['proposed_on'], $in['note'] ?? null))]);
    }

    public function confirmDate(Request $request, string $assignment): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $a = $this->visible($request, $assignment);
        $in = $request->validate(['scheduled_on' => ['required', 'date_format:Y-m-d']]);

        return $this->write($request, $a, 'confirm-date', $in, fn (User $u): array => ['assignment' => AssignmentView::row($this->actions->confirmDate($a->id, $u, $in['scheduled_on']))]);
    }

    public function message(Request $request, string $assignment): JsonResponse
    {
        $a = $this->visible($request, $assignment);
        $in = $request->validate(['kind' => ['required', Rule::in(['ask', 'blocker', 'note', 'answer'])], 'body' => ['required', 'string', 'min:1', 'max:2000'], 'grounded_on' => ['sometimes', 'array', 'max:20'], 'grounded_on.*' => ['uuid']]);
        $user = $this->user($request);
        if ($in['kind'] !== 'answer' && ! $this->staff($user) && $a->assignee_user_id !== $user->id) {
            return ApiResponse::error('forbidden', 'This assignment is not yours.', 403);
        }

        return $this->write($request, $a, 'message', $in, fn (User $u): array => ['assignment' => AssignmentView::row($this->actions->message($a->id, $u, $in['kind'], trim($in['body']), array_values(array_map('strtolower', $in['grounded_on'] ?? []))))]);
    }

    public function shot(Request $request, string $assignment, string $shot): JsonResponse
    {
        $a = $this->owned($request, $assignment);
        $in = $request->validate(['done' => ['required', 'boolean']]);

        return $this->write($request, $a, 'shot:'.$shot, $in, fn (User $u): array => ['assignment' => AssignmentView::row($this->actions->markShot($a->id, $u, $shot, (bool) $in['done']))]);
    }

    public function workspace(Request $request, string $assignment): JsonResponse
    {
        $a = $this->owned($request, $assignment);
        $in = $request->validate([
            'outline' => ['sometimes', 'array', 'max:50'], 'outline.*.note' => ['required', 'string', 'max:500'], 'outline.*.footage_id' => ['nullable', 'uuid'],
            'sequence' => ['sometimes', 'array', 'max:200'], 'sequence.*.footage_id' => ['required', 'uuid'], 'sequence.*.in_ms' => ['required', 'integer', 'min:0'], 'sequence.*.out_ms' => ['required', 'integer', 'gt:sequence.*.in_ms'], 'sequence.*.note' => ['nullable', 'string', 'max:500'],
            'subtitles' => ['sometimes', 'array'], 'subtitles.en' => ['sometimes', 'string', 'max:20000'], 'subtitles.ckb' => ['sometimes', 'string', 'max:20000'], 'subtitles.ar' => ['sometimes', 'string', 'max:20000'],
            'music_direction' => ['sometimes', 'string', 'max:2000'],
        ]);
        if (array_diff(array_keys($request->json()->all()), ['outline', 'sequence', 'subtitles', 'music_direction']) !== []) {
            throw ValidationException::withMessages(['input' => 'Unsupported fields.']);
        }

        return $this->write($request, $a, 'workspace', $in, fn (User $u): array => ['assignment' => AssignmentView::row($this->actions->saveWorkspace($a->id, $u, $in))]);
    }

    public function submit(Request $request, string $assignment): JsonResponse
    {
        $a = $this->owned($request, $assignment);

        return $this->write($request, $a, 'submit', [], fn (User $u): array => ['assignment' => AssignmentView::row($this->actions->submit($a->id, $u))]);
    }

    public function uploadFootage(Request $request, string $assignment): JsonResponse
    {
        $a = $this->owned($request, $assignment, true);
        Gate::authorize(Permission::UploadFootage->value);
        $request->validate(['file' => ['required', 'file', 'max:2097152']]);
        $key = (string) $request->header('Idempotency-Key');
        if ($key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'An Idempotency-Key header of 1 to 255 characters is required.']);
        }

        try {
            $result = $this->upload->handle($a->id, $this->user($request), $request->file('file'));
        } catch (AssignmentRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }

        return ApiResponse::ok(['footage' => $result['footage']->toView()], $result['created'] ? 201 : 200);
    }

    public function tags(Request $request, string $assignment, string $footage): JsonResponse
    {
        $a = $this->owned($request, $assignment, true);
        $in = $request->validate(['tags' => ['required', 'array', 'max:60'], 'tags.*.label' => ['required', 'string', 'min:1', 'max:80'], 'tags.*.start_ms' => ['nullable', 'integer', 'min:0'], 'tags.*.end_ms' => ['nullable', 'integer', 'min:0']]);
        $found = $this->scope->runAsOwner(fn () => FootageAsset::query()->where('assignment_id', $a->id)->find(strtolower($footage)));
        if (! $found instanceof FootageAsset) {
            return ApiResponse::error('not_found', 'Footage not found.', 404);
        }

        return $this->write($request, $a, 'tags:'.$found->id, $in, fn (User $u): array => ['footage' => $this->actions->tag(FootageAsset::query()->findOrFail($found->id), $in['tags'])->toView()]);
    }

    public function thumbnail(Request $request, string $assignment, string $footage): Response
    {
        $a = $this->visible($request, $assignment);
        // An editor sees the thumbnails of the shoot their edit follows (the shoot row itself is not theirs).
        $found = $this->scope->runAsOwner(fn () => FootageAsset::query()->whereIn('assignment_id', array_filter([$a->id, $a->source_assignment_id]))->find(strtolower($footage)));
        if (! $found instanceof FootageAsset || $found->thumbnail_key === null || ! Storage::disk('local')->exists($found->thumbnail_key)) {
            return ApiResponse::error('not_found', 'No thumbnail for this footage.', 404);
        }

        return response()->file(Storage::disk('local')->path($found->thumbnail_key), ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function revision(Request $request, string $assignment): JsonResponse
    {
        $a = $this->owned($request, $assignment, true);
        $in = $request->validate(['subject_artifact_id' => ['required', 'uuid'], 'scene_ref' => ['nullable', 'string', 'max:80'], 'message' => ['required', 'string', 'min:1', 'max:2000']]);
        $key = (string) $request->header('Idempotency-Key');

        return $this->write($request, $a, 'revision', $in, fn (User $u): array => ['revision_request' => $this->revisions->handle(
            $u, $a, strtolower($in['subject_artifact_id']), $in['scene_ref'] ?? null, trim($in['message']), hash('sha256', $key.':'.$a->id),
        )->toView()], 201);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  Closure(User): array<string, mixed>  $work
     */
    private function write(Request $request, ProductionAssignment $a, string $operation, array $input, Closure $work, int $createdStatus = 200): JsonResponse
    {
        $user = $this->user($request);
        try {
            $result = $this->writes->run($a->client_id, 'user:'.$user->id, "production:{$a->id}:{$operation}", (string) $request->header('Idempotency-Key'), $input, fn (): array => $work($user));
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        } catch (AssignmentRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (CapacityRefused $e) {
            $this->events->record(EventType::ProductionCapacityRefused, 'user:'.$user->id, 'Date change refused: '.$e->reason, $a->client_id, $e->details());

            return ApiResponse::error('capacity_refused', $e->render((string) $user->locale), 422, $e->details());
        }

        return ApiResponse::ok($result['data'], $result['created'] ? $createdStatus : 200);
    }

    /** The assignment, if the user's row scope shows it (404 otherwise: a videographer cannot tell it exists). */
    private function visible(Request $request, string $id): ProductionAssignment
    {
        Gate::authorize(Permission::ProductionDashboards->value);

        return ProductionAssignment::query()->findOrFail(strtolower($id));
    }

    /** The assignment, for a write only its assignee (or, for footage and revisions, owner and producer) may make. */
    private function owned(Request $request, string $id, bool $staffMay = false): ProductionAssignment
    {
        $a = $this->visible($request, $id);
        $user = $this->user($request);
        if ($a->assignee_user_id !== $user->id && ! ($staffMay && $this->staff($user))) {
            abort(403, 'This assignment is not yours.');
        }

        return $a;
    }

    private function staff(User $u): bool
    {
        return $u->role_rbac->can(Permission::ViewOffice);
    }

    private function user(Request $request): User
    {
        $u = $request->user();
        assert($u instanceof User);

        return $u;
    }
}
