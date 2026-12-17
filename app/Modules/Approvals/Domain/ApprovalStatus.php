<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Domain;

/** `approvals.status` (docs/PROTOCOLS.md section 7). A decision is written once. */
enum ApprovalStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case ReviseRequested = 'revise_requested';
    /** Withdrawn because its run was cancelled; nobody decided it. */
    case Cancelled = 'cancelled';
}
