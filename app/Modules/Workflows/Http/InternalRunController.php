<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Http;

use App\Modules\Director\Application\DirectorCards;
use App\Modules\Director\Application\DirectorToolContext;
use App\Modules\Director\Domain\TurnRefused;
use App\Modules\Director\Http\DirectorController;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `graph_read_runs`. RLS already limits rows to the token's client; a `client_id` filter naming a
 * different client is refused with `client_isolation` (docs/TOOL-PERMISSIONS.md rule 2) so the
 * caller can tell "forbidden" from "no runs".
 */
final class InternalRunController
{
    public function index(Request $request): JsonResponse
    {
        $query = WorkflowRun::query()->latest('created_at')->limit(50);
        $client = $request->query('client_id');
        if (is_string($client)) {
            if (! ClientId::isValid($client)) {
                return ApiResponse::error('invalid_input', 'client_id must be a UUID.', 422);
            }
            $tokenClient = AuthenticateCapabilityToken::claims($request)->clientId;
            if ($tokenClient !== null && ! $tokenClient->equals(ClientId::fromString($client))) {
                return ApiResponse::error('client_isolation', 'client_id is outside this token\'s client.', 403);
            }
            $query->where('client_id', strtolower($client));
        }

        return ApiResponse::ok($query->get()->map(self::present(...))->all());
    }

    public function show(Request $request, string $run, DirectorCards $cards): JsonResponse
    {
        $model = WorkflowRun::query()->with('steps')->find($run);
        if ($model === null) {
            return ApiResponse::error('not_found', 'Run not found.', 404);
        }
        // A Director turn token also gets a run card (docs/PROTOCOLS.md section 10).
        try {
            $context = DirectorToolContext::optional(AuthenticateCapabilityToken::claims($request));
        } catch (TurnRefused $e) {
            return DirectorController::refused($e);
        }
        try {
            $card = $context === null ? [] : ['card' => $cards->issue($context->user->id, $context->turn->id, 'graph_read_runs', 'run', DirectorCards::runBody($model, 'read'))];
        } catch (TurnRefused $e) {
            return DirectorController::refused($e);
        }

        return ApiResponse::ok(self::present($model) + $card + [
            'steps' => $model->steps->map(fn (RunStep $s): array => [
                'id' => $s->id,
                'key' => $s->key,
                'role_key' => $s->role_key,
                'status' => $s->status,
                'attempt' => $s->attempt,
            ])->all(),
        ]);
    }

    /** @return array<string, mixed> */
    private static function present(WorkflowRun $run): array
    {
        return [
            'id' => $run->id,
            'client_id' => $run->client_id,
            'definition_key' => $run->definition_key,
            'definition_version' => $run->definition_version,
            'status' => $run->status,
            'outcome' => $run->outcome,
            'budget_usd' => $run->budget_usd,
            'cost_usd' => $run->cost_usd,
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }
}
