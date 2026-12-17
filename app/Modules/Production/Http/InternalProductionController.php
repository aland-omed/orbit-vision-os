<?php

declare(strict_types=1);

namespace App\Modules\Production\Http;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Events\Domain\EventType;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Production\Application\AssignProduction;
use App\Modules\Production\Application\CapacityPlanner;
use App\Modules\Production\Application\ProductionEvents;
use App\Modules\Production\Domain\AssignmentRefused;
use App\Modules\Production\Domain\CapacityRefused;
use App\Modules\Production\Infrastructure\FootageAsset;
use App\Modules\Production\Infrastructure\ProductionAssignment;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Application\BlockStep;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** `production_assign` and `capacity_read` (scope `production:write`): the Producer's step token only. */
final readonly class InternalProductionController
{
    public function __construct(private MemoryWrites $writes, private CapacityPlanner $planner, private AssignProduction $assign, private ProductionEvents $events, private BlockStep $block) {}

    public function assign(Request $request): JsonResponse
    {
        $claims = AuthenticateCapabilityToken::claims($request);
        if ($refused = $this->refuse($claims)) {
            return $refused;
        }
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }
        $data = $request->validate(ProductionController::rules());
        if (array_diff(array_keys($request->all()), array_keys(ProductionController::rules())) !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys.']]);
        }
        $tokenClient = $claims->clientId;
        $client = $tokenClient === null ? '' : $tokenClient->value;
        $stepId = (string) $claims->stepId;
        $step = RunStep::query()->find($stepId);
        if (! $step instanceof RunStep || $step->stepStatus() !== StepStatus::Running) {
            return ApiResponse::error('step_not_running', 'The step is not running.', 409);
        }

        try {
            $result = $this->writes->run($client, "role:{$claims->roleKey}", 'production:assign:'.$stepId, $key, $data,
                fn (): array => ['assignment' => AssignmentView::row($this->assign->handle($client, "role:{$claims->roleKey}", $data, $step->run_id, $stepId, $claims->roleKey))]);
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        } catch (AssignmentRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (CapacityRefused $e) {
            $this->events->record(EventType::ProductionCapacityRefused, "role:{$claims->roleKey}", 'Assignment refused: '.$e->reason, $client, $e->details(), $step->run_id, $stepId, $claims->roleKey);
            $this->block->handle($step, 'capacity', 'Not enough capacity for the booking; step blocked for the producer', $e->details());

            return ApiResponse::error('capacity_refused', $e->getMessage(), 409, $e->details());
        }

        return ApiResponse::ok($result['data'], $result['created'] ? 201 : 200);
    }

    public function capacity(Request $request): JsonResponse
    {
        $claims = AuthenticateCapabilityToken::claims($request);
        if ($refused = $this->refuse($claims)) {
            return $refused;
        }
        $data = $request->validate(['week_of' => ['required', 'date_format:Y-m-d'], 'assignment_id' => ['sometimes', 'uuid']]);
        $out = ['week_start' => CapacityPlanner::weekStart($data['week_of'])->format('Y-m-d'), 'people' => $this->planner->people($data['week_of'])];
        if (isset($data['assignment_id'])) {
            $assignment = ProductionAssignment::query()->find($data['assignment_id']);
            if (! $assignment instanceof ProductionAssignment) {
                return ApiResponse::error('not_found', 'Assignment not found.', 404);
            }
            $out['footage'] = FootageAsset::query()->where('assignment_id', $assignment->id)->orderBy('created_at')->get()
                ->map(fn (FootageAsset $f): array => $f->toView())->all();
            $out['footage_note'] = 'Metadata comes from ingestion only. Anything not listed here is unknown.';
        }

        return ApiResponse::ok($out);
    }

    private function refuse(CapabilityClaims $claims): ?JsonResponse
    {
        if ($claims->roleKey !== 'producer' || $claims->stepId === null || $claims->clientId === null) {
            return ApiResponse::error('forbidden', 'Production tools belong to the Producer\'s steps.', 403);
        }

        return null;
    }
}
