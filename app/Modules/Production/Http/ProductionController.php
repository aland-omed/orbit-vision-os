<?php

declare(strict_types=1);

namespace App\Modules\Production\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Production\Application\AssignProduction;
use App\Modules\Production\Application\CapacityPlanner;
use App\Modules\Production\Application\ProductionEvents;
use App\Modules\Production\Domain\AssignmentRefused;
use App\Modules\Production\Domain\CapacityRefused;
use App\Modules\Production\Infrastructure\Availability;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Availability, capacity and assigning (docs/API-CONTRACTS.md "Phase 4 production"). */
final readonly class ProductionController
{
    public function __construct(private MemoryWrites $writes, private CapacityPlanner $planner, private AssignProduction $assign, private ProductionEvents $events) {}

    public function setAvailability(Request $request): JsonResponse
    {
        $actor = $request->user();
        assert($actor instanceof User);
        $data = $request->validate([
            'user_id' => ['sometimes', 'uuid'], 'entries' => ['required', 'array', 'min:1', 'max:62'],
            'entries.*.date' => ['required', 'date_format:Y-m-d'], 'entries.*.hours' => ['required', 'numeric', 'min:0', 'max:24'], 'entries.*.note' => ['nullable', 'string', 'max:200'],
        ]);
        $target = isset($data['user_id']) ? strtolower($data['user_id']) : $actor->id;
        if ($target !== $actor->id) {
            Gate::authorize(Permission::ViewOffice->value);
        }
        $person = $target === $actor->id ? $actor : User::query()->find($target);
        if (! $person instanceof User || ! in_array($person->role_rbac, [Role::Videographer, Role::Editor], true)) {
            return ApiResponse::error('not_found', 'Availability is kept for videographers and editors.', 404);
        }
        if ($target === $actor->id && ! $actor->role_rbac->can(Permission::ProductionDashboards)) {
            return ApiResponse::error('forbidden', 'This account cannot keep availability.', 403);
        }
        foreach ($data['entries'] as $entry) {
            Availability::query()->updateOrCreate(['user_id' => $person->id, 'date' => $entry['date']], ['hours' => round((float) $entry['hours'], 1), 'note' => $entry['note'] ?? null] + ['id' => (string) Str::uuid7()]);
        }
        $week = isset($data['entries'][0]['date']) ? $this->planner->week($person->id, $data['entries'][0]['date']) : null;

        return ApiResponse::ok(['user_id' => $person->id, 'saved' => count($data['entries']), 'first_week' => $week]);
    }

    public function capacity(Request $request): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $data = $request->validate(['week_of' => ['required', 'date_format:Y-m-d']]);

        return ApiResponse::ok(['week_start' => CapacityPlanner::weekStart($data['week_of'])->format('Y-m-d'), 'people' => $this->planner->people($data['week_of'])]);
    }

    public function assign(Request $request, string $client): JsonResponse
    {
        Gate::authorize('view', Client::query()->findOrFail($client));
        Gate::authorize(Permission::ViewOffice->value);
        Gate::authorize(Permission::ManageClients->value);
        $data = $request->validate(self::rules());
        $client = strtolower($client);
        $actor = 'user:'.(string) $request->user()?->getAuthIdentifier();

        try {
            $result = $this->writes->run($client, $actor, 'production:assign', (string) $request->header('Idempotency-Key'), $data,
                fn (): array => ['assignment' => AssignmentView::row($this->assign->handle($client, $actor, $data))]);
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        } catch (AssignmentRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (CapacityRefused $e) {
            $this->events->record(EventType::ProductionCapacityRefused, $actor, 'Assignment refused: '.$e->reason, $client, $e->details());

            return ApiResponse::error('capacity_refused', $e->render($this->locale($request)), 422, $e->details());
        }

        return ApiResponse::ok($result['data'], $result['created'] ? 201 : 200);
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'work_item_id' => ['required', 'uuid'], 'assignee_user_id' => ['required', 'uuid'],
            'shoot_days' => ['sometimes', 'numeric', 'min:0.5', 'max:10'], 'edit_hours' => ['sometimes', 'numeric', 'min:0.5', 'max:80'],
            'scheduled_on' => ['required', 'date_format:Y-m-d'], 'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:scheduled_on'],
            'brief_artifact_id' => ['nullable', 'uuid'], 'source_assignment_id' => ['nullable', 'uuid'],
        ];
    }

    private function locale(Request $request): string
    {
        $locale = (string) $request->user()?->locale;

        return in_array($locale, ['en', 'ckb', 'ar'], true) ? $locale : 'en';
    }
}
