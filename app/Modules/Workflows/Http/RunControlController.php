<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Http;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Application\StopRun;
use App\Modules\Workflows\Domain\RunNotStoppable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** `POST /api/v1/runs/{id}/stop` (`control-ai`, CSRF through `web`, `Idempotency-Key`). */
final class RunControlController
{
    public function stop(Request $request, string $run, StopRun $stop): JsonResponse
    {
        Gate::authorize(Permission::ControlAi->value);
        $user = $request->user();
        assert($user instanceof User);
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }

        try {
            return ApiResponse::ok($stop->handle(strtolower($run), $user, $key));
        } catch (RunNotStoppable $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }
    }
}
