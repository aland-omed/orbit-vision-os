<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Domain;

/** The owner's decision on `POST /api/v1/approvals`, and what it records. */
enum ApprovalDecision: string
{
    case Approve = 'approve';
    case Reject = 'reject';
    case Revise = 'revise';

    /** Reason codes for a rejection or a revise request (docs/PROTOCOLS.md section 7). */
    public const REASON_CODES = ['off_brief', 'wrong_angle', 'factually_wrong', 'weak_evidence', 'off_brand', 'wrong_timing', 'cultural_fit', 'not_needed', 'other'];

    public const NOTE_MAX = 2000;

    public function status(): ApprovalStatus
    {
        return match ($this) {
            self::Approve => ApprovalStatus::Approved,
            self::Reject => ApprovalStatus::Rejected,
            self::Revise => ApprovalStatus::ReviseRequested,
        };
    }

    /** The word in `approval.recorded` (`approved`, `rejected`, `revise`). */
    public function recorded(): string
    {
        return match ($this) {
            self::Approve => 'approved',
            self::Reject => 'rejected',
            self::Revise => 'revise',
        };
    }

    /** A rejection or a revise carries a structured reason and free text. */
    public function needsReason(): bool
    {
        return $this !== self::Approve;
    }
}
