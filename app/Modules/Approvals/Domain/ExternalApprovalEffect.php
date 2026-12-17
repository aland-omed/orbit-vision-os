<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Domain;

use App\Modules\Approvals\Infrastructure\ExternalApproval;

/**
 * What deciding an external approval does to its subject (a publication, an ad change, a report).
 * Implemented by the owning module and tagged `external_approval_effects`.
 */
interface ExternalApprovalEffect
{
    /** The `external_approvals.subject_type` this effect handles. */
    public function subjectType(): string;

    /** Runs inside the decision's transaction, after the approval row has been decided. */
    public function decided(ExternalApproval $approval, bool $approved): void;
}
