<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Policy\Application\ValidateCapabilityToken;
use App\Modules\Policy\Domain\InvalidCapabilityToken;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Contracts\ContractViolation;
use App\Modules\Shared\Contracts\StepCompletePayload;
use App\Modules\Shared\Contracts\StepFailPayload;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Application\CompleteStep;
use App\Modules\Workflows\Application\CompletionOutcome;
use App\Modules\Workflows\Application\ReportStepFailure;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;
use stdClass;

/**
 * Step lifecycle calls from the agent service. `heartbeat` is sent every 15 s while a step runs;
 * a step that is no longer running answers 409 so the agent aborts its session. `complete`
 * records the result (docs/API-CONTRACTS.md section B): heartbeat takes the step's own capability
 * token, completion the service token plus the step's own capability JWT in `X-Capability-Token`
 * (revocation and expiry ignored on that route only, docs/DECISIONS.md D1).
 */
final class InternalStepController
{
    public const MAX_COMPLETION_BYTES = 262_144;

    public function heartbeat(Request $request, string $step): JsonResponse
    {
        $claims = AuthenticateCapabilityToken::claims($request);
        if ($claims->stepId === null || $claims->stepId !== strtolower($step)) {
            return ApiResponse::error('scope', 'Token is not for this step.', 403);
        }

        if ((bool) (SystemFlag::query()->find('ai_paused')?->value['paused'] ?? false)) {
            return ApiResponse::error('paused', 'AI work is paused; stop the session.', 409);
        }
        // A paused client stops its running sessions too (security review M2).
        if ($claims->clientId !== null && Client::query()->whereKey($claims->clientId->value)->whereNotNull('ai_paused_at')->exists()) {
            return ApiResponse::error('paused', 'AI work for this client is paused; stop the session.', 409);
        }

        $now = CarbonImmutable::now();
        $updated = RunStep::query()->whereKey($step)->where('status', 'running')->update(['heartbeat_at' => $now]);
        if ($updated === 0) {
            $status = RunStep::query()->whereKey($step)->value('status');

            return ApiResponse::error('step_not_running', 'Step is '.(is_string($status) ? $status : 'unknown').'; stop the session.', 409);
        }

        return ApiResponse::ok(['status' => 'running', 'heartbeat_at' => $now->toIso8601ZuluString('millisecond')]);
    }

    public function complete(Request $request, string $step, CompleteStep $complete, ValidateCapabilityToken $tokens): JsonResponse
    {
        $step = strtolower($step);
        $tokenRow = $this->reportToken($request, $step, $tokens);
        if ($tokenRow instanceof JsonResponse) {
            return $tokenRow;
        }

        // Decoded twice: arrays for the contract DTO, objects for schema validation, where `{}`
        // and `[]` must stay distinct.
        try {
            $raw = $request->getContent();
            $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            $objects = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
            if (! is_array($data) || ! $objects instanceof stdClass) {
                throw new ContractViolation('step_complete: body must be a JSON object');
            }
            $payload = StepCompletePayload::fromArray($data);
            $output = $objects->structured_output ?? null;
            if (! $output instanceof stdClass) {
                throw ContractViolation::field('step_complete', 'structured_output', 'an object');
            }
        } catch (JsonException) {
            return ApiResponse::error('invalid_input', 'Body is not valid JSON.', 422);
        } catch (ContractViolation $e) {
            return ApiResponse::error('invalid_input', $e->getMessage(), 422);
        }

        try {
            $outcome = $complete->handle($step, $tokenRow, $payload, $output);
        } catch (ModelNotFoundException) {
            return ApiResponse::error('not_found', 'Step not found.', 404);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This session already reported different costs.', 409);
        }

        return self::answer($step, $outcome);
    }

    /**
     * `POST /internal/v1/steps/{id}/fail` (docs/API-CONTRACTS.md section C.1): the same two-token
     * authentication, size bound and answers as completion.
     */
    public function fail(Request $request, string $step, ReportStepFailure $report, ValidateCapabilityToken $tokens): JsonResponse
    {
        $step = strtolower($step);
        $tokenRow = $this->reportToken($request, $step, $tokens);
        if ($tokenRow instanceof JsonResponse) {
            return $tokenRow;
        }
        try {
            $data = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($data) || array_is_list($data)) {
                throw new ContractViolation('step_fail: body must be a JSON object');
            }
            $payload = StepFailPayload::fromArray($data);
        } catch (JsonException) {
            return ApiResponse::error('invalid_input', 'Body is not valid JSON.', 422);
        } catch (ContractViolation $e) {
            return ApiResponse::error('invalid_input', $e->getMessage(), 422);
        }

        try {
            $outcome = $report->handle($step, $tokenRow, $payload);
        } catch (ModelNotFoundException) {
            return ApiResponse::error('not_found', 'Step not found.', 404);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This session already reported different costs.', 409);
        }

        return self::answer($step, $outcome);
    }

    /**
     * The step's capability JWT from `X-Capability-Token`, checked for completion-type reports
     * (revocation and expiry ignored, D1), bound to this step, and the body bounded before parsing.
     */
    private function reportToken(Request $request, string $step, ValidateCapabilityToken $tokens): CapabilityToken|JsonResponse
    {
        $jwt = $request->header('X-Capability-Token');
        if (! is_string($jwt) || $jwt === '') {
            return ApiResponse::error('invalid_token', 'The step\'s capability token is required in X-Capability-Token.', 401);
        }
        try {
            [$claims, $tokenRow] = $tokens->forCompletion($jwt);
        } catch (InvalidCapabilityToken $e) {
            Log::warning('completion token rejected', ['reason' => $e->getMessage(), 'step_id' => $step]);

            return ApiResponse::error('invalid_token', 'Capability token rejected.', 401);
        }
        if ($claims->stepId === null || $claims->stepId !== $step) {
            return ApiResponse::error('scope', 'Token is not for this step.', 403);
        }
        // Bounded before parsing (review M6).
        if (strlen($request->getContent()) > self::MAX_COMPLETION_BYTES) {
            return ApiResponse::error('payload_too_large', 'Completion bodies are limited to 256 KB.', 413);
        }

        return $tokenRow;
    }

    private static function answer(string $step, CompletionOutcome $outcome): JsonResponse
    {
        if ($outcome->code === null) {
            return ApiResponse::ok(['step_id' => $step, 'status' => $outcome->stepStatus]);
        }
        $error = ['code' => $outcome->code, 'message' => $outcome->message];
        if ($outcome->fields !== []) {
            $error['fields'] = $outcome->fields;
        }

        return new JsonResponse(['ok' => false, 'data' => null, 'error' => $error], $outcome->status);
    }
}
