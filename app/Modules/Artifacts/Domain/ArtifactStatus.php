<?php

declare(strict_types=1);

namespace App\Modules\Artifacts\Domain;

/**
 * Artifact v0 statuses (docs/SCHEMA.md). `draft` when written; `pending_approval` when the gated
 * step that wrote it completes; then the approval decision: `approved`, or `rejected` (reject and
 * revise; a revision is a new version). `approved` and `rejected` never change again (trigger).
 */
enum ArtifactStatus: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
