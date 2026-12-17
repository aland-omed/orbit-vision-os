<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Application;

use App\Modules\Approvals\Domain\ApprovalDecision;
use App\Modules\Approvals\Domain\ApprovalPermissions;
use App\Modules\Approvals\Domain\ApprovalRefused;
use App\Modules\Approvals\Domain\ApprovalStatus;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Application\ArtifactApprovals;
use App\Modules\Calendar\Application\CreateWorkItemsFromPlan;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Application\OnboardingGates;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\BlockStep;
use App\Modules\Workflows\Application\QueueReadySteps;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Domain\StepDefinition;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\DispatchReadySteps;
use App\Modules\Workflows\Infrastructure\InterruptAgentStep;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * `POST /api/v1/approvals` (p1.approval, docs/PROTOCOLS.md sections 7 and 9): records a person's
 * decision on a pending approval, once.
 *
 * - approve: the step's `awaiting_approval_kind` marker is cleared; dependents may queue (run back
 *   to `running`, dispatcher woken), or the run completes with `outcome: approved` when nothing
 *   follows.
 * - reject: the run's open steps are cancelled and the run completes with `outcome: rejected`.
 * - revise: attempt n+1 of the gated step is queued with the note in its context pack (the pack
 *   reads `revision_requests` from these rows). The gated output gets at most `revision_rounds - 1` (default MAX_REVISIONS)
 *   revisions (rule 9: two rounds of model work, then a human): the next revise creates the
 *   attempt blocked with reason `human`.
 *
 * The approval is found under the caller's own database scope first (RLS decides whether it
 * exists for them), then decided under owner scope in one transaction. Locks are taken in the
 * order every writer of a run uses: the run's steps (by id), then the run, then the approval
 * (CancelRun: steps, run, then it withdraws approvals; CompleteStep: step, run, then it opens the
 * approval), so a decision and a cancellation cannot deadlock (security review L1). Events last.
 *
 * Idempotent: the decision stores a hash of `user:<id>:<Idempotency-Key>` and of the body; the same
 * key and body return the stored answer, anything else with that key is an IdempotencyConflict.
 */
final readonly class DecideApproval
{
    /** Revisions allowed when the definition cannot be read: the default 2 rounds of model work. */
    public const MAX_REVISIONS = StepDefinition::DEFAULT_REVISION_ROUNDS - 1;

    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent, private BlockStep $block, private ArtifactApprovals $artifacts, private WorkflowDefinitions $definitions, private OnboardingGates $gates) {}

    /**
     * @return array{approval_id: string, status: string, run_id: string, run_status: string, run_outcome: string|null, next_step_id: string|null}
     *
     * @throws ApprovalRefused
     * @throws IdempotencyConflict
     */
    public function handle(string $approvalId, User $user, ApprovalDecision $decision, ?string $note, ?string $reasonCode, string $idempotencyKey): array
    {
        // Visible under the caller's own scope, or it does not exist for them.
        $visible = Approval::query()->find(strtolower($approvalId));
        if (! $visible instanceof Approval) {
            throw new ApprovalRefused('not_found', 404, 'Not found.');
        }
        if (! ApprovalPermissions::canDecide($user->role_rbac, $visible->kind)) {
            throw new ApprovalRefused('forbidden', 403, 'This action is not allowed for your role.');
        }

        return $this->decide($visible, $user, $decision, $note, $reasonCode, $idempotencyKey);
    }

    /** Internal-only standing policy entry point; never exposed as an agent tool. */
    public function approveAsDirector(string $approvalId): void
    {
        $this->scope->runAsOwner(function () use ($approvalId): void {
            $approval = Approval::query()->findOrFail($approvalId);
            app(DirectorApprovalPolicy::class)->assertEligible($approval);
            $this->decide($approval, null, ApprovalDecision::Approve, 'Internal draft approved under owner standing policy.', null, "director:{$approvalId}");
        });
    }

    /** @return array{approval_id: string, status: string, run_id: string, run_status: string, run_outcome: string|null, next_step_id: string|null} */
    private function decide(Approval $visible, ?User $user, ApprovalDecision $decision, ?string $note, ?string $reasonCode, string $idempotencyKey): array
    {
        $actor = $user === null ? 'role:director' : "user:{$user->id}";
        $keyHash = hash('sha256', "{$actor}:{$idempotencyKey}");
        $bodyHash = hash('sha256', json_encode([$visible->id, $decision->value, $note, $reasonCode], JSON_THROW_ON_ERROR));

        $result = DB::transaction(fn (): array => $this->scope->runAsOwner(function () use ($visible, $user, $decision, $note, $reasonCode, $keyHash, $bodyHash, $actor): array {
            RunStep::query()->where('run_id', $visible->run_id)
                ->where(fn ($q) => $q->whereKey($visible->step_id)->orWhereIn('status', StepStatus::open()))
                ->orderBy('id')->lockForUpdate()->get();
            $run = WorkflowRun::query()->lockForUpdate()->findOrFail($visible->run_id);
            $approval = Approval::query()->lockForUpdate()->findOrFail($visible->id);
            if ($approval->decision_key === $keyHash) {
                if ($approval->decision_hash !== $bodyHash || $approval->decision_result === null) {
                    throw new IdempotencyConflict('This idempotency key was used for a different decision.');
                }

                return ['replay' => true, 'interrupt' => []] + self::storedAnswer($approval->decision_result);
            }
            if (Approval::query()->where('decision_key', $keyHash)->exists()) {
                throw new IdempotencyConflict('This idempotency key was used for a different approval.');
            }
            if ($approval->approvalStatus() !== ApprovalStatus::Pending) {
                throw new ApprovalRefused('approval_decided', 409, "This approval is already {$approval->status}.");
            }
            $step = RunStep::query()->findOrFail($approval->step_id);
            if ($run->runStatus()->isTerminal() || $step->stepStatus() !== StepStatus::Completed || $step->awaiting_approval_kind !== $approval->kind) {
                throw new ApprovalRefused('approval_decided', 409, 'This approval no longer waits for a decision.');
            }

            if ($user === null) {
                app(DirectorApprovalPolicy::class)->assertEligible($approval, false);
            }
            if ($decision === ApprovalDecision::Approve) {
                $this->gates->assertCanApprove($approval);
            }
            $now = CarbonImmutable::now();
            $maxRevisions = $this->maxRevisions($step);
            $step->update(['awaiting_approval_kind' => null]);
            $effect = match ($decision) {
                ApprovalDecision::Approve => $this->approve($run, $approval, $actor),
                ApprovalDecision::Reject => $this->reject($run, $approval, $user ?? throw new InvalidArgumentException('Only a person may reject.'), $reasonCode),
                ApprovalDecision::Revise => $this->revise($run, $step, $approval, $reasonCode, $maxRevisions),
            };
            // The artifacts under this approval take the decision (p1.roles_v0); a reject also
            // withdraws the run's other owed approvals, whose artifacts go back to draft.
            $decidedArtifacts = $this->artifacts->applyDecision($approval, $decision);
            if ($decision === ApprovalDecision::Approve && $approval->kind === 'plan') {
                // p4.calendar: an approved monthly plan becomes work items, in this transaction.
                app(CreateWorkItemsFromPlan::class)->handle($decidedArtifacts, $actor);
            }
            if ($decision === ApprovalDecision::Reject) {
                $this->artifacts->withdraw($run->id);
            }
            $run->refresh();
            // The revision limit (rule 9): the new attempt is blocked for a person below, which
            // blocks the running run too; the stored answer says so already (decided once).
            $limitReached = $decision === ApprovalDecision::Revise && $approval->round >= $maxRevisions;
            $answer = [
                'approval_id' => $approval->id,
                'status' => $decision->status()->value,
                'run_id' => $run->id,
                'run_status' => $limitReached ? RunStatus::Blocked->value : $run->status,
                'run_outcome' => $run->outcome,
                'next_step_id' => $effect->nextStep?->id,
            ];
            $approval->update([
                'status' => $decision->status()->value,
                'decision_note' => $note,
                'reason_code' => $reasonCode,
                'decided_by' => $user?->id,
                'decided_at' => $now,
                'decision_key' => $keyHash,
                'decision_hash' => $bodyHash,
                'decision_result' => $user === null ? $answer + ['source' => 'director_policy', 'actor' => $actor, 'policy' => DirectorApprovalPolicy::VERSION] : $answer,
            ]);

            app(QueueProductionContinuation::class)->handle($approval->refresh(), $run, $decidedArtifacts);

            // Events last (RecordEvent ordering rule).
            $clientId = $run->client_id === null ? null : ClientId::fromString($run->client_id);
            $this->recordEvent->handle(new EventData(
                type: EventType::ApprovalRecorded,
                actor: $actor,
                summary: mb_substr("Approval {$decision->recorded()} for {$step->key} ({$approval->kind})", 0, 200),
                source: $user === null ? EventSource::Laravel : EventSource::Human,
                payload: ['approval_id' => $approval->id, 'kind' => $approval->kind, 'decision' => $decision->recorded(), 'reason_code' => $reasonCode, 'round' => $approval->round, 'next_step_id' => $effect->nextStep?->id],
                runId: $run->id,
                stepId: $step->id,
                roleKey: $step->role_key,
                clientId: $clientId,
                id: EventIds::for("approval:{$approval->id}", 'recorded'),
            ));
            foreach ($effect->events as $event) {
                $this->recordEvent->handle($event);
            }
            if ($effect->runEvent !== null) {
                $this->recordEvent->handle($effect->runEvent);
            }
            if ($limitReached && $effect->nextStep !== null) {
                $this->block->handle($effect->nextStep, 'human', "Revision limit reached for {$step->key} ({$maxRevisions} allowed): a person decides", ['approval_id' => $approval->id, 'revision_limit' => $maxRevisions]);
            }

            return ['replay' => false, 'interrupt' => $effect->interrupt] + $answer;
        }));

        if (! $result['replay']) {
            DB::afterCommit(fn () => DispatchReadySteps::dispatch());
            foreach ($result['interrupt'] as $stepId => $startCount) {
                DB::afterCommit(fn () => InterruptAgentStep::dispatch((string) $stepId, $startCount));
            }
        }
        unset($result['replay'], $result['interrupt']);

        return $result;
    }

    private function approve(WorkflowRun $run, Approval $approval, string $actor): DecisionEffect
    {
        $open = (int) DB::selectOne(
            "select count(*) as n from (select distinct on (key) status, awaiting_approval_kind from run_steps where run_id = ? and consultation_id is null order by key, attempt desc) latest
             where status <> 'completed' or awaiting_approval_kind is not null",
            [$run->id],
        )->n;
        if ($open === 0) {
            $run->transitionTo(RunStatus::Completed, ['finished_at' => CarbonImmutable::now(), 'outcome' => 'approved']);

            return new DecisionEffect(runEvent: $this->runCompleted($run, $actor, ['outcome' => 'approved', 'approval_id' => $approval->id]));
        }
        if ($run->runStatus() === RunStatus::AwaitingApproval) {
            $run->transitionTo(RunStatus::Running);
        }

        return new DecisionEffect;
    }

    private function reject(WorkflowRun $run, Approval $approval, User $user, ?string $reasonCode): DecisionEffect
    {
        $interrupt = [];
        $now = CarbonImmutable::now();
        $cancelled = [];
        foreach (RunStep::query()->where('run_id', $run->id)->whereIn('status', StepStatus::open())->orderBy('id')->get() as $open) {
            if ($open->stepStatus() === StepStatus::Running) {
                $interrupt[$open->id] = $open->start_count;
            }
            $open->transitionTo(StepStatus::Cancelled, ['finished_at' => $now]);
            $cancelled[] = $open->id;
        }
        DB::update('update capability_tokens set revoked_at = ? where run_id = ? and revoked_at is null', [$now->utc()->format('Y-m-d H:i:s.u\Z'), $run->id]);
        Blocker::query()->where('run_id', $run->id)->whereNull('resolved_at')->update(['resolution' => 'rejected', 'resolved_at' => $now, 'resolved_by' => $user->id]);
        // The run's other owed approvals are withdrawn with it (security review L2).
        Approval::query()->where('run_id', $run->id)->where('status', ApprovalStatus::Pending->value)->whereKeyNot($approval->id)
            ->update(['status' => ApprovalStatus::Cancelled->value, 'decided_at' => $now, 'updated_at' => $now]);
        $run->transitionTo(RunStatus::Completed, ['finished_at' => $now, 'outcome' => 'rejected']);

        return new DecisionEffect(runEvent: $this->runCompleted($run, "user:{$user->id}", ['outcome' => 'rejected', 'approval_id' => $approval->id, 'reason_code' => $reasonCode, 'cancelled_step_ids' => $cancelled]), interrupt: $interrupt);
    }

    /**
     * A new attempt of the gated step, queued; dependency edges move to it as in recovery, so the
     * dependents wait for the revised output.
     */
    private function revise(WorkflowRun $run, RunStep $step, Approval $approval, ?string $reasonCode, int $maxRevisions): DecisionEffect
    {
        if ($run->runStatus() === RunStatus::AwaitingApproval) {
            $run->transitionTo(RunStatus::Running);
        }
        $retry = app(QueueRevisionAttempt::class)->handle($step);

        $events = [];
        if ($approval->round < $maxRevisions) {
            $events[] = new EventData(
                type: EventType::RevisionStarted,
                actor: 'system',
                summary: mb_substr("Revision round {$this->roundOf($approval)} of {$step->key} for {$step->role_key}", 0, 200),
                source: EventSource::Laravel,
                payload: ['approval_id' => $approval->id, 'round' => $this->roundOf($approval), 'previous_step_id' => $step->id, 'reason_code' => $reasonCode],
                runId: $retry->run_id,
                stepId: $retry->id,
                roleKey: $retry->role_key,
                clientId: $retry->client_id === null ? null : ClientId::fromString($retry->client_id),
                id: EventIds::for("step:{$retry->id}", 'revision_started'),
            );
        }
        $events[] = QueueReadySteps::queuedEvent($retry);

        return new DecisionEffect(nextStep: $retry, events: $events);
    }

    /**
     * The answer stored with the decision, read back for a replay.
     *
     * @param  array<string, mixed>  $stored
     * @return array{approval_id: string, status: string, run_id: string, run_status: string, run_outcome: string|null, next_step_id: string|null}
     */
    private static function storedAnswer(array $stored): array
    {
        $optional = fn (string $k): ?string => is_string($stored[$k] ?? null) ? $stored[$k] : null;

        return [
            'approval_id' => (string) $optional('approval_id'),
            'status' => (string) $optional('status'),
            'run_id' => (string) $optional('run_id'),
            'run_status' => (string) $optional('run_status'),
            'run_outcome' => $optional('run_outcome'),
            'next_step_id' => $optional('next_step_id'),
        ];
    }

    /** Revisions the step's definition allows: `revision_rounds` - 1 (rule 9; default 2 rounds). */
    private function maxRevisions(RunStep $step): int
    {
        try {
            return $this->definitions->stepFor($step)->maxRevisions();
        } catch (InvalidArgumentException) {
            return self::MAX_REVISIONS; // definition not loaded: the default
        }
    }

    private function roundOf(Approval $approval): int
    {
        return $approval->round + 1;
    }

    /** @param array<string, mixed> $payload */
    private function runCompleted(WorkflowRun $run, string $actor, array $payload): EventData
    {
        return new EventData(
            type: EventType::RunCompleted,
            actor: $actor,
            summary: mb_substr("Run {$run->definition_key} completed ({$payload['outcome']})", 0, 200),
            source: $actor === 'role:director' ? EventSource::Laravel : EventSource::Human,
            payload: ['workflow' => $run->definition_key, 'cost_usd_estimate' => (string) $run->cost_usd] + $payload,
            runId: $run->id,
            clientId: $run->client_id === null ? null : ClientId::fromString($run->client_id),
            id: EventIds::for("run:{$run->id}", 'completed'),
        );
    }
}
