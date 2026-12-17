<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Application;

use App\Modules\Approvals\Domain\ApprovalStatus;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Approvals\Infrastructure\ApproveInternalDraft;
use App\Modules\Artifacts\Application\ArtifactApprovals;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\DB;

/**
 * The pending approval a gated step owes, created by CompleteStep in the transaction that completes
 * the step and sets its `awaiting_approval_kind` marker (p1.approval). Its id is derived from the
 * step and kind, so a replayed completion finds the same row. `round` counts the revise requests
 * already made for this step key in the run. The artifacts the step put under its gate become the
 * approval's subject (`pending_approval`, p1.roles_v0). The caller records the returned event last.
 */
final readonly class OpenApproval
{
    public function __construct(private ArtifactApprovals $artifacts) {}

    /** @return array{0: Approval, 1: EventData} */
    public function handle(RunStep $step, string $kind): array
    {
        $id = EventIds::for("approval:{$step->id}:{$kind}", 'row');
        $round = Approval::query()->where('run_id', $step->run_id)->where('step_key', $step->key)
            ->where('status', ApprovalStatus::ReviseRequested->value)->count();
        Approval::query()->insertOrIgnore([
            'id' => $id,
            'client_id' => $step->client_id,
            'run_id' => $step->run_id,
            'step_id' => $step->id,
            'step_key' => $step->key,
            'subject_type' => Approval::SUBJECT_STEP_OUTPUT,
            'subject_id' => $step->id,
            'kind' => $kind,
            'round' => $round,
            'status' => ApprovalStatus::Pending->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $approval = Approval::query()->findOrFail($id);
        $artifactIds = $this->artifacts->submitForApproval($step, $approval);

        DB::afterCommit(fn () => ApproveInternalDraft::dispatch($approval->id));

        return [$approval, new EventData(
            type: EventType::ApprovalRequested,
            actor: 'system',
            summary: mb_substr("Approval requested for {$step->key} ({$kind})", 0, 200),
            source: EventSource::Laravel,
            payload: ['approval_id' => $approval->id, 'kind' => $kind, 'subject_type' => $approval->subject_type, 'subject_id' => $approval->subject_id, 'round' => $approval->round, 'artifact_ids' => $artifactIds],
            runId: $step->run_id,
            stepId: $step->id,
            roleKey: $step->role_key,
            clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
            id: EventIds::for("approval:{$approval->id}", 'requested'),
        )];
    }
}
