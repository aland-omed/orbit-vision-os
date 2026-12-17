<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application\Qa;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Shared\Contracts\PreApprovalCheck;
use App\Modules\Shared\Contracts\PreApprovalResult;

/**
 * The deterministic gate before `approval:graphic` (docs/API-CONTRACTS.md "Phase 3 QA"): the graphic or carousel the
 * gated step wrote is checked through every design spec it names. Laravel code, not a prompt, decides: the owner is
 * asked to approve only graphics whose checks passed.
 */
final readonly class GraphicQaGate implements PreApprovalCheck
{
    public function __construct(private RunArtifactQa $qa) {}

    public function evaluate(string $stepId, string $approvalKind): ?PreApprovalResult
    {
        if ($approvalKind !== 'graphic') {
            return null;
        }
        $drafts = Artifact::query()->where('step_id', $stepId)->whereIn('kind', ['graphic', 'carousel'])->whereIn('status', ['draft', 'pending_approval']);
        $submitted = (clone $drafts)->whereNotNull('submitted_at')->exists() ? $drafts->whereNotNull('submitted_at') : $drafts;
        $artifacts = $submitted->orderBy('created_at')->orderBy('id')->get();
        if ($artifacts->isEmpty()) {
            return null;
        }
        $reports = [];
        $failures = [];
        $error = null;
        foreach ($artifacts as $artifact) {
            $outcome = $this->qa->handle($artifact);
            $reports = [...$reports, ...$outcome->reports];
            if ($outcome->status === 'error') {
                $error = $outcome->error ?? 'QA could not run.';
            } elseif ($outcome->status === 'fail') {
                $failures = [...$failures, ...$outcome->failures()];
            }
        }
        if ($error !== null) {
            return new PreApprovalResult('error', $error);
        }
        if ($failures !== []) {
            return new PreApprovalResult('fail', (new QaOutcome('fail', $reports))->findingsText(), ['failures' => array_slice($failures, 0, 20), 'artifact_ids' => $artifacts->pluck('id')->all()]);
        }

        return new PreApprovalResult('pass');
    }
}
