<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Http;

use App\Modules\Approvals\Application\DecideApproval;
use App\Modules\Approvals\Domain\ApprovalDecision;
use App\Modules\Approvals\Domain\ApprovalRefused;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * `POST /api/v1/approvals` (docs/API-CONTRACTS.md section A): session auth, CSRF through `web`,
 * the user's RLS scope, `Idempotency-Key`. Permission is checked per approval kind by DecideApproval.
 */
final class ApprovalController
{
    public function decide(Request $request, DecideApproval $decide): JsonResponse
    {
        $user = $request->user();
        assert($user instanceof User);
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }
        $data = $request->validate([
            'approval_id' => ['required', 'uuid'],
            'decision' => ['required', 'string', Rule::enum(ApprovalDecision::class)],
            'note' => ['nullable', 'string', 'max:'.ApprovalDecision::NOTE_MAX, 'required_if:decision,reject,revise'],
            'reason_code' => ['nullable', 'string', Rule::in(ApprovalDecision::REASON_CODES), 'required_if:decision,reject,revise', 'prohibited_if:decision,approve'],
        ]);
        $decision = ApprovalDecision::from((string) $data['decision']);
        $note = isset($data['note']) && is_string($data['note']) && $data['note'] !== '' ? $data['note'] : null;
        $reason = isset($data['reason_code']) && is_string($data['reason_code']) ? $data['reason_code'] : null;

        try {
            return ApiResponse::ok($decide->handle((string) $data['approval_id'], $user, $decision, $note, $reason, $key));
        } catch (ApprovalRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }
    }
}
