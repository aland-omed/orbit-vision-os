<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Http;

use App\Modules\Approvals\Domain\ApprovalStatus;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** `graph_read_approvals` (`GET /internal/v1/approvals`): rows under the token's scope (RLS). */
final class InternalApprovalController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', Rule::enum(ApprovalStatus::class)],
            'run_id' => ['nullable', 'uuid'],
        ]);
        $query = Approval::query()->latest('created_at')->orderByDesc('id')->limit(50);
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (isset($data['run_id'])) {
            $query->where('run_id', strtolower((string) $data['run_id']));
        }
        $approvals = $query->get();
        $roles = RunStep::query()->whereIn('id', $approvals->pluck('step_id'))->pluck('role_key', 'id');

        return ApiResponse::ok($approvals->map(fn (Approval $a): array => [
            'id' => $a->id,
            'kind' => $a->kind,
            'status' => $a->status,
            'run_id' => $a->run_id,
            'step_id' => $a->step_id,
            'role_key' => $roles->get($a->step_id),
            'client_id' => $a->client_id,
            'round' => $a->round,
            'created_at' => $a->created_at?->toIso8601ZuluString('microsecond'),
            'decided_at' => $a->decided_at?->toIso8601ZuluString('microsecond'),
        ])->values()->all());
    }
}
