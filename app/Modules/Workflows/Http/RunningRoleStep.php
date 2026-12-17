<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Http;

use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * What an agent-facing Phase 6 endpoint checks before it does anything (the scope itself is the
 * route's `capability:<scope>` middleware): the token is a client step token of the one role the
 * tool belongs to, the step is running, and for writes the emergency stop is off. A prompt is never
 * the enforcement point (docs/PRINCIPLES.md rule 3).
 */
final readonly class RunningRoleStep
{
    public function __construct(private EmergencyStop $stop) {}

    /**
     * @return array{claims: CapabilityClaims, client: string, step: RunStep}|JsonResponse
     */
    public function resolve(Request $request, string $role, bool $write): array|JsonResponse
    {
        $claims = AuthenticateCapabilityToken::claims($request);
        if ($claims->roleKey !== $role || $claims->stepId === null || $claims->clientId === null) {
            return ApiResponse::error('forbidden', "This tool belongs to a {$role} step.", 403);
        }
        $client = $claims->clientId->value;
        $step = RunStep::query()->find($claims->stepId);
        if (! $step instanceof RunStep || $step->stepStatus() !== StepStatus::Running || $step->client_id !== $client) {
            return ApiResponse::error('step_not_running', 'The step is not running.', 409);
        }
        if ($write && $this->stop->activeFor($client) !== null) {
            return ApiResponse::error('paused', 'AI work is paused; nothing external can be requested.', 409);
        }

        return ['claims' => $claims, 'client' => $client, 'step' => $step];
    }

    /** @throws ValidationException */
    public static function idempotencyKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }

        return $key;
    }
}
