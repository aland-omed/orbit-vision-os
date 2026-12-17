<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * Code that runs before an approval gate opens an approval for the owner (p3.qa: deterministic graphic QA). The result
 * is computed before the completion transaction (it may call other services); the transaction only reads it.
 */
interface PreApprovalCheck
{
    /**
     * @param  string  $approvalKind  the gate's kind (`graphic`)
     * @return PreApprovalResult|null null when nothing is checked for this step
     */
    public function evaluate(string $stepId, string $approvalKind): ?PreApprovalResult;
}
