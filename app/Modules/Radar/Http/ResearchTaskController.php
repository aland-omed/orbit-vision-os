<?php

declare(strict_types=1);

namespace App\Modules\Radar\Http;

use App\Modules\Creative\Domain\RasterUpload;
use App\Modules\Radar\Application\ResearchTasks;
use App\Modules\Radar\Infrastructure\ResearchTask;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\IntelWrites;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Human research tasks and their structured capture (docs/API-CONTRACTS.md "Radar"). */
final readonly class ResearchTaskController
{
    public function __construct(private ResearchTasks $tasks, private IntelWrites $writes) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('control-ai');
        $data = $request->validate(['status' => ['nullable', Rule::in(['open', 'captured', 'closed'])], 'sector' => ['nullable', 'string', 'max:64']]);
        $query = ResearchTask::query()->orderBy('due_at')->orderBy('id');
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (isset($data['sector'])) {
            $query->where('sector', mb_strtolower(trim($data['sector'])));
        }

        return ApiResponse::ok(['tasks' => array_values($query->limit(200)->get()->map(fn (ResearchTask $t): array => $t->present())->all())]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage-clients');
        IntelWrites::known($request, ['sector', 'title', 'instructions', 'assignee_user_id', 'due_at']);
        $data = $request->validate([
            'sector' => ['required', 'string', 'min:1', 'max:64'], 'title' => ['required', 'string', 'min:1', 'max:200'], 'instructions' => ['required', 'string', 'min:1', 'max:4000'],
            'assignee_user_id' => ['nullable', 'uuid', 'exists:users,id'], 'due_at' => ['required', 'date'],
        ]);
        $userId = (string) $request->user()?->getAuthIdentifier();

        return $this->writes->write($request, null, 'research-task:create', $data, fn (): array => ['task' => $this->tasks->create($userId, $data)->present()]);
    }

    public function capture(Request $request, string $id): JsonResponse
    {
        Gate::authorize('manage-clients');
        IntelWrites::known($request, ['findings', 'minutes_spent']);
        $data = $request->validate([
            'findings' => ['required', 'array', 'min:1', 'max:'.ResearchTasks::MAX_FINDINGS], 'findings.*.headline' => ['required', 'string', 'min:1', 'max:200'],
            'findings.*.detail' => ['nullable', 'string', 'max:2000'], 'findings.*.source_url' => ['required', 'string', 'max:2048', 'regex:#^https://#', 'url:https'],
            'findings.*.observed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'findings.*.screenshot_key' => ['nullable', 'string', 'max:300', 'regex:#^radar/[0-9a-f-]{36}/[0-9a-f]{64}\.png$#'],
            'minutes_spent' => ['required', 'integer', 'min:1', 'max:240'],
        ]);
        $id = strtolower($id);

        return $this->writes->write($request, null, 'research-task:capture:'.$id, $data, fn (): array => ['task' => $this->tasks->capture($id, $data, CarbonImmutable::now())->present()], 200);
    }

    public function evidence(Request $request, string $id): JsonResponse
    {
        Gate::authorize('manage-clients');
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $upload = $request->file('file');
        if (! $upload instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => 'Upload a PNG or JPEG screenshot.']);
        }
        $image = RasterUpload::fromUpload($upload);
        $id = strtolower($id);

        return $this->writes->write($request, null, 'research-task:evidence:'.$id, ['sha256' => $image->sha256], fn (): array => ['screenshot_key' => $this->tasks->evidence($id, $image->png, $image->sha256)]);
    }

    public function close(Request $request, string $id): JsonResponse
    {
        Gate::authorize('manage-clients');
        IntelWrites::known($request, []);
        $id = strtolower($id);

        return $this->writes->write($request, null, 'research-task:close:'.$id, [], function () use ($id): array {
            $r = $this->tasks->close($id, CarbonImmutable::now());

            return ['task' => $r['task']->present(), 'opportunities_created' => $r['opportunities']];
        }, 200);
    }
}
