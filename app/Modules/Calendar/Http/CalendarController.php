<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Http;

use App\Modules\Calendar\Application\CalendarView;
use App\Modules\Calendar\Application\CreateWorkItem;
use App\Modules\Calendar\Application\ScheduleWorkItem;
use App\Modules\Calendar\Domain\SchedulingRefused;
use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Shared\Http\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Owner-only calendar reads and scheduling writes (docs/API-CONTRACTS.md "Phase 4 calendar"). */
final readonly class CalendarController
{
    public function __construct(private MemoryWrites $writes, private CalendarView $view, private CreateWorkItem $create, private ScheduleWorkItem $schedule) {}

    public function show(Request $request, string $client): JsonResponse
    {
        $this->authorize($client);
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        if (CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) > 62) {
            throw ValidationException::withMessages(['to' => 'Ask for at most 62 days at a time.']);
        }

        return ApiResponse::ok($this->view->handle(strtolower($client), $data['from'], $data['to']));
    }

    public function store(Request $request, string $client): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['kind', 'stage', 'title', 'scheduled_on', 'depends_on']);
        $data = $request->validate([
            'kind' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'], 'stage' => ['required', Rule::in(['shoot', 'edit', 'publish'])],
            'title' => ['required', 'string', 'min:1', 'max:200'], 'scheduled_on' => ['nullable', 'date_format:Y-m-d'],
            'depends_on' => ['sometimes', 'array', 'max:10'], 'depends_on.*' => ['uuid'],
        ]);
        $client = strtolower($client);

        return $this->write($request, $client, 'workitem:create', $data, fn (): array => ['item' => $this->present($this->create->handle(
            $client, (string) $request->user()?->getAuthIdentifier(), $data['kind'], $data['stage'], trim($data['title']), $data['scheduled_on'] ?? null, $data['depends_on'] ?? [],
        ))], 201);
    }

    public function reschedule(Request $request, string $client, string $item): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['scheduled_on']);
        $data = $request->validate(['scheduled_on' => ['present', 'nullable', 'date_format:Y-m-d']]);
        $client = strtolower($client);
        $item = strtolower($item);

        return $this->write($request, $client, 'workitem:schedule:'.$item, $data, fn (): array => ['item' => $this->present($this->schedule->handle($client, $item, $data['scheduled_on']))], 200);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  \Closure(): array<string, mixed>  $work
     */
    private function write(Request $request, string $client, string $operation, array $input, \Closure $work, int $createdStatus): JsonResponse
    {
        try {
            $result = $this->writes->run($client, (string) $request->user()?->getAuthIdentifier(), $operation, (string) $request->header('Idempotency-Key'), $input, $work);
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        } catch (SchedulingRefused $e) {
            return ApiResponse::error('scheduling_refused', $e->render($this->locale($request)), 422, ['reason' => $e->reason] + $e->params);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? $createdStatus : 200);
    }

    private function locale(Request $request): string
    {
        $asked = $request->query('locale');
        $locale = is_string($asked) ? $asked : (string) $request->user()?->locale;

        return in_array($locale, ['en', 'ckb', 'ar'], true) ? $locale : 'en';
    }

    /** @return array<string, mixed> */
    private function present(WorkItem $i): array
    {
        return ['id' => $i->id, 'kind' => $i->kind, 'stage' => $i->stage, 'title' => $i->title, 'status' => $i->status, 'scheduled_on' => $i->scheduledOn(),
            'deliverable_id' => $i->deliverable_id, 'period_start' => $i->periodStart(), 'notes' => $i->notes];
    }

    private function authorize(string $client, bool $write = false): void
    {
        Gate::authorize('view', Client::query()->findOrFail($client));
        Gate::authorize('control-ai');
        if ($write) {
            Gate::authorize('manage-clients');
        }
    }

    /** @param list<string> $fields */
    private function known(Request $request, array $fields): void
    {
        if (array_diff(array_keys($request->json()->all()), $fields) !== []) {
            throw ValidationException::withMessages(['input' => 'Unsupported fields.']);
        }
    }
}
