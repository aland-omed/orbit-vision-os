<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** Read-only data behind the Work and Archive tabs of the client detail page. */
final class ClientWorkController
{
    public function work(string $client): JsonResponse
    {
        $this->authorize($client);
        $runs = WorkflowRun::query()->where('client_id', $client)->latest('created_at')->latest('id')->limit(50)->get();

        return ApiResponse::ok(['runs' => $runs->map(fn (WorkflowRun $r): array => [
            'id' => $r->id, 'definition_key' => $r->definition_key, 'status' => $r->status, 'outcome' => $r->outcome, 'cost_usd' => (string) $r->cost_usd,
            'created_at' => $r->created_at?->toIso8601ZuluString(), 'started_at' => $r->started_at?->toIso8601ZuluString(), 'finished_at' => $r->finished_at?->toIso8601ZuluString(),
        ])->all()]);
    }

    public function archive(string $client): JsonResponse
    {
        $this->authorize($client);
        $rows = Artifact::query()->where('client_id', $client)->where('status', 'approved')->latest('decided_at')->latest('id')->limit(100)->get();

        return ApiResponse::ok(['artifacts' => $rows->map(fn (Artifact $a): array => [
            'id' => $a->id, 'kind' => $a->kind, 'title' => $a->title, 'version' => $a->version, 'run_id' => $a->run_id, 'decided_at' => $a->decided_at?->toIso8601ZuluString(),
        ])->all()]);
    }

    private function authorize(string $client): void
    {
        $model = Client::query()->findOrFail($client);
        Gate::authorize('viewAny', Client::class);
        Gate::authorize('view', $model);
    }
}
