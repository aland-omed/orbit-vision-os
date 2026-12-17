<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Http;

use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Application\BuildContextPack;
use App\Modules\Workflows\Infrastructure\ContextPack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `context_read`: a step session reads its own context pack. RLS limits rows to the token's
 * client; the pack must also belong to the token's step, run and client.
 */
final class InternalContextController
{
    public function show(Request $request, string $pack): JsonResponse
    {
        $claims = AuthenticateCapabilityToken::claims($request);
        $model = ContextPack::query()->find($pack);
        if ($model === null) {
            return ApiResponse::error('not_found', 'Context pack not found.', 404);
        }
        if ($claims->stepId === null || $claims->stepId !== $model->step_id || $claims->runId !== $model->run_id || $claims->clientId?->value !== $model->client_id) {
            return ApiResponse::error('scope', 'This context pack belongs to another step.', 403);
        }

        return ApiResponse::ok([
            'id' => $model->id,
            'step_id' => $model->step_id,
            'version' => $model->version,
            'token_estimate' => $model->token_estimate,
            'included_refs' => $model->included_refs,
            'content' => BuildContextPack::cacheOrder($model->content),
        ]);
    }
}
