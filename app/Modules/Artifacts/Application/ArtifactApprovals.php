<?php

declare(strict_types=1);

namespace App\Modules\Artifacts\Application;

use App\Modules\Approvals\Domain\ApprovalDecision;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Domain\ArtifactStatus;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;

/**
 * Artifact status follows the approval of the gated step that wrote it (p1.roles_v0, docs/PROTOCOLS.md
 * section 7). Called inside the callers' transactions, under owner scope:
 * - when a gated step completes (OpenApproval): its submitted drafts, or every draft it wrote when it
 *   submitted none, become `pending_approval` under the new approval;
 * - when the owner decides (DecideApproval): `approve` → `approved`; `reject` and `revise` →
 *   `rejected` (a revision is a new version written by the next attempt);
 * - when a pending approval is withdrawn with its run (CancelRun, or reject's other approvals):
 *   back to `draft`, nobody decided them.
 * `approved` and `rejected` artifacts never change again (database trigger).
 */
final class ArtifactApprovals
{
    /** @return list<string> the artifact ids now under the approval */
    public function submitForApproval(RunStep $step, Approval $approval): array
    {
        $drafts = Artifact::query()->where('step_id', $step->id)->where('status', ArtifactStatus::Draft->value);
        $subject = (clone $drafts)->whereNotNull('submitted_at')->exists() ? $drafts->whereNotNull('submitted_at') : $drafts;
        $ids = array_values(array_map('strval', $subject->orderBy('created_at')->orderBy('id')->pluck('id')->all()));
        if ($ids !== []) {
            Artifact::query()->whereIn('id', $ids)->update([
                'status' => ArtifactStatus::PendingApproval->value,
                'approval_id' => $approval->id,
                'updated_at' => CarbonImmutable::now(),
            ]);
        }

        return $ids;
    }

    /** @return list<string> the artifact ids decided */
    public function applyDecision(Approval $approval, ApprovalDecision $decision): array
    {
        $status = $decision === ApprovalDecision::Approve ? ArtifactStatus::Approved : ArtifactStatus::Rejected;
        $query = Artifact::query()->where('approval_id', $approval->id)->where('status', ArtifactStatus::PendingApproval->value);
        $ids = array_values(array_map('strval', (clone $query)->pluck('id')->all()));
        $now = CarbonImmutable::now();
        $query->update(['status' => $status->value, 'decided_at' => $now, 'updated_at' => $now]);

        return $ids;
    }

    /** Pending artifacts of a run whose approvals were withdrawn go back to `draft`. */
    public function withdraw(string $runId): void
    {
        Artifact::query()->where('run_id', $runId)->where('status', ArtifactStatus::PendingApproval->value)
            ->update(['status' => ArtifactStatus::Draft->value, 'updated_at' => CarbonImmutable::now()]);
    }
}
