<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

/**
 * Event types from docs/PROTOCOLS.md section 1 that exist so far. Add a case only together
 * with its protocol row (office-events skill).
 */
enum EventType: string
{
    case RunCreated = 'run.created';
    case StepQueued = 'step.queued';
    case StepStarted = 'step.started';
    case ToolInvoked = 'tool.invoked';
    case ToolDenied = 'tool.denied';
    case SubagentStarted = 'subagent.started';
    case SubagentCompleted = 'subagent.completed';
    case ArtifactCreated = 'artifact.created';
    case ArtifactVersioned = 'artifact.versioned';
    case HandoffCreated = 'handoff.created';
    case ConsultationRequested = 'consultation.requested';
    case ConsultationAnswered = 'consultation.answered';
    case RevisionStarted = 'revision.started';
    case ApprovalRequested = 'approval.requested';
    case ApprovalRecorded = 'approval.recorded';
    case StepAwaitingApproval = 'step.awaiting_approval';
    case StepBlocked = 'step.blocked';
    case StepFailed = 'step.failed';
    case StepRecovered = 'step.recovered';
    case StepCompleted = 'step.completed';
    case RunCompleted = 'run.completed';
    case RunCancelled = 'run.cancelled';
    case CodexTaskStarted = 'codex.task.started';
    case CodexTaskCompleted = 'codex.task.completed';
    case CodexTaskFailed = 'codex.task.failed';
    case CodexTaskPaused = 'codex.task.paused';
    case CodexFileChanged = 'codex.file.changed';
    case RenderCompleted = 'render.completed';
    case SessionResumed = 'session.resumed';
    case SystemAiPaused = 'system.ai_paused';
    case SystemAiResumed = 'system.ai_resumed';
    case ClientAiPaused = 'client.ai_paused';
    case ClientAiResumed = 'client.ai_resumed';
    case PublishScheduled = 'publish.scheduled';
    case PublishCompleted = 'publish.completed';
    case PublishFailed = 'publish.failed';
    case PublishTestRecorded = 'publish.test_recorded';
    case PublishBlocked = 'publish.blocked';
    case AdsChangeProposed = 'ads.change_proposed';
    case AdsChangeApplied = 'ads.change_applied';
    case AdsChangeTestRecorded = 'ads.change_test_recorded';
    case ProductionAssigned = 'production.assigned';
    case ProductionCapacityRefused = 'production.capacity_refused';
    case ProductionUpdated = 'production.updated';
    case ProductionFootageIngested = 'production.footage_ingested';
    case RevisionRequested = 'revision.requested';
    case ClientReviewDecided = 'client_review.decided';
    case ReviewRequested = 'review.requested';
    case ReviewCompleted = 'review.completed';
    case AssignmentCreated = 'assignment.created';
    case AssignmentCompleted = 'assignment.completed';

    /**
     * Types the agent service may put on the Redis Stream. Step lifecycle (`step.*`) is Laravel's:
     * it is recorded by the lifecycle endpoints when Laravel accepts the agent's ack, completion
     * or failure, so the office never shows a lifecycle fact Laravel did not record.
     */
    public function isAgentEmittable(): bool
    {
        return in_array($this, [
            self::ToolInvoked, self::ToolDenied, self::SubagentStarted, self::SubagentCompleted,
            self::CodexTaskStarted, self::CodexTaskCompleted, self::CodexTaskFailed, self::CodexFileChanged,
            self::SessionResumed,
        ], true);
    }

    public function isCodex(): bool
    {
        return str_starts_with($this->value, 'codex.');
    }
}
