<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Http;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Application\ConsultationLedger;
use App\Modules\Workflows\Application\RequestConsultation;
use App\Modules\Workflows\Domain\ConsultationRefused;
use App\Modules\Workflows\Infrastructure\Consultation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * `consult_ask` (docs/API-CONTRACTS.md section B): the asking step posts a question, then reads the
 * consultation until it is answered. Reads are limited to the asking step's own consultations.
 */
final class InternalConsultationController
{
    public function store(Request $request, RequestConsultation $consult): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }
        $data = $request->validate([
            'to_role' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,63}$/'],
            'question' => ['required', 'string', 'min:1', 'max:2000'],
            'context_refs' => ['nullable', 'array', 'max:10'],
            'context_refs.*' => ['array:kind,id'],
            'context_refs.*.kind' => ['required', 'string', 'max:40'],
            'context_refs.*.id' => ['required', 'string', 'max:128'],
        ]);
        /** @var list<array<string, mixed>> $refs */
        $refs = array_values($data['context_refs'] ?? []);

        try {
            $result = $consult->handle(AuthenticateCapabilityToken::claims($request), (string) $data['to_role'], (string) $data['question'], $refs, $key);
        } catch (ConsultationRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }

        return ApiResponse::ok(['consultation' => self::body($result['consultation'], null, null)], $result['status']);
    }

    public function show(Request $request, string $consultation, ConsultationLedger $ledger): JsonResponse
    {
        $claims = AuthenticateCapabilityToken::claims($request);
        $row = Str::isUuid($consultation) ? Consultation::query()->find(strtolower($consultation)) : null;
        // Another step's consultation does not exist for this token.
        if (! $row instanceof Consultation || $claims->stepId === null || $row->asking_step_id !== $claims->stepId) {
            return ApiResponse::error('not_found', 'Consultation not found.', 404);
        }
        $fresh = $ledger->refresh($row);

        return ApiResponse::ok(['consultation' => self::body($fresh['consultation'], $fresh['child']?->status, $fresh['blocker_reason'])]);
    }

    /** @return array<string, mixed> */
    private static function body(Consultation $c, ?string $childStatus, ?string $blockerReason): array
    {
        $body = [
            'id' => $c->id,
            'status' => $c->status,
            'to_role' => $c->to_role,
            'consulted_step_id' => $c->consulted_step_id,
            'child_step_status' => $childStatus,
        ];
        if ($blockerReason !== null) {
            $body['blocker_reason'] = $blockerReason;
        }
        if ($c->status === Consultation::ANSWERED) {
            $body['answer'] = $c->answer;
            $body['confidence'] = $c->answer_detail['confidence'] ?? null;
            $body['sources'] = $c->answer_detail['sources'] ?? [];
        }

        return $body;
    }
}
