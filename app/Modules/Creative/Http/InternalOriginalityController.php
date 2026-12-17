<?php

declare(strict_types=1);

namespace App\Modules\Creative\Http;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Creative\Application\CheckOriginality;
use App\Modules\Creative\Domain\OriginalityRefused;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** `originality_check` (docs/API-CONTRACTS.md section B): scope `knowledge:read`, the Creative Director's step token only. */
final class InternalOriginalityController
{
    public function check(Request $request, CheckOriginality $check): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }
        $data = $request->validate(['artifact_id' => ['required', 'uuid']]);
        if (array_diff(array_keys($request->all()), ['artifact_id']) !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys.']]);
        }

        try {
            $result = $check->handle(AuthenticateCapabilityToken::claims($request), (string) $data['artifact_id'], $key);
        } catch (OriginalityRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }

        return ApiResponse::ok(['originality' => $result['check']->toView()], $result['status']);
    }
}
