<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Application;

use App\Modules\Approvals\Domain\ApprovalDecision;
use App\Modules\Approvals\Domain\ApprovalStatus;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Application\ArtifactApprovals;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Application\QueueReadySteps;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Infrastructure\RunStep;

/**
 * A revision the platform asks for by itself, before an owner approval is ever opened (p3.qa: deterministic QA failed).
 * It uses the same machinery as the owner's revise decision, so the step's revision rounds apply: a `revise_requested`
 * approval row (no `decided_by`, `decision_result.source` names the source), the step's artifacts rejected, the next
 * attempt queued with the note in its context pack, and, when the limit is reached, that attempt created blocked for
 * a person (rule 9). Called inside the completion transaction under owner scope; the caller records the events.
 */
final readonly class OpenAutomaticRevision
{
    public function __construct(private ArtifactApprovals $artifacts, private QueueRevisionAttempt $queue) {}

    /**
     * @param  array<string, mixed>  $detail
     * @return array{approval: Approval, retry: RunStep, events: list<EventData>, limit_reached: bool}
     */
    public function handle(RunStep $step, string $kind, string $source, string $note, int $maxRevisions, array $detail = []): array
    {
        $round = Approval::query()->where('run_id', $step->run_id)->where('step_key', $step->key)->where('status', ApprovalStatus::ReviseRequested->value)->count();
        $id = EventIds::for("approval:{$step->id}:{$kind}", 'row');
        Approval::query()->insertOrIgnore([
            'id' => $id, 'client_id' => $step->client_id, 'run_id' => $step->run_id, 'step_id' => $step->id, 'step_key' => $step->key,
            'subject_type' => Approval::SUBJECT_STEP_OUTPUT, 'subject_id' => $step->id, 'kind' => $kind, 'round' => $round,
            'status' => ApprovalStatus::ReviseRequested->value, 'reason_code' => 'other', 'decision_note' => mb_substr($note, 0, 4000), 'decided_at' => now(),
            'decision_result' => json_encode(['source' => $source] + $detail, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $approval = Approval::query()->findOrFail($id);
        $this->artifacts->submitForApproval($step, $approval);
        $this->artifacts->applyDecision($approval, ApprovalDecision::Revise);
        $retry = $this->queue->handle($step);

        $events = [];
        $limit = $approval->round >= $maxRevisions;
        if (! $limit) {
            $events[] = new EventData(
                type: EventType::RevisionStarted,
                actor: 'system',
                summary: mb_substr('Revision round '.($approval->round + 1)." of {$step->key} for {$step->role_key} ({$source} checks failed)", 0, 200),
                source: EventSource::Laravel,
                payload: ['approval_id' => $approval->id, 'round' => $approval->round + 1, 'previous_step_id' => $step->id, 'reason_code' => "{$source}_failed"],
                runId: $retry->run_id,
                stepId: $retry->id,
                roleKey: $retry->role_key,
                clientId: $retry->client_id === null ? null : ClientId::fromString($retry->client_id),
                id: EventIds::for("step:{$retry->id}", 'revision_started'),
            );
        }
        $events[] = QueueReadySteps::queuedEvent($retry);

        return ['approval' => $approval, 'retry' => $retry, 'events' => $events, 'limit_reached' => $limit];
    }
}
