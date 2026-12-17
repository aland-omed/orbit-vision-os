<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Approvals\Application\OpenApproval;
use App\Modules\Approvals\Application\OpenAutomaticRevision;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Calendar\Application\PlanChecks;
use App\Modules\Costs\Application\RecordStepCompletionCosts;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Shared\Contracts\PreApprovalCheck;
use App\Modules\Shared\Contracts\PreApprovalResult;
use App\Modules\Shared\Contracts\StepCompletePayload;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Domain\StepDefinition;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Domain\StructuredOutputSchema;
use App\Modules\Workflows\Infrastructure\DispatchReadySteps;
use App\Modules\Workflows\Infrastructure\Handoff;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\StepSession;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Handles `POST /internal/v1/steps/{id}/complete` (docs/PROTOCOLS.md section 9, "Completion").
 *
 * In one transaction, step row locked first: the costs are recorded and the step's reservation
 * released (spend is now known, whatever the step's state), then a running step's structured
 * output is validated against its envelope schema. Valid: the step completes, its tokens are
 * revoked, a handoff is written for every dependent step, and the run advances (awaiting approval
 * at an approval gate, completed when every step is). Invalid: FailStep. Events are recorded last;
 * the dispatcher is woken after commit.
 *
 * Authentication (D1) is the service token plus the step's own capability JWT, checked by the
 * controller; the reported session id is data, adopted when none is stored yet.
 *
 * Idempotent per (step, session): cost rows are keyed by session, and a replay finds the step
 * already completed or failed by that session and returns the same answer.
 */
final readonly class CompleteStep
{
    public function __construct(
        private DatabaseScope $scope,
        private RecordEvent $recordEvent,
        private RecordStepCompletionCosts $costs,
        private FailStep $fail,
        private BlockStep $block,
        private WorkflowDefinitions $definitions,
        private OpenApproval $openApproval,
        private ConsultationLedger $consultations,
        private PreApprovalCheck $preApproval,
        private OpenAutomaticRevision $autoRevision,
    ) {}

    /**
     * @param  CapabilityToken  $token  the verified token row the completion was sent with (D1)
     * @param  stdClass  $structuredOutput  the same output decoded with objects kept as objects
     *
     * @throws ModelNotFoundException when the step does not exist
     * @throws IdempotencyConflict when this session already reported different costs (RecordCost)
     */
    public function handle(string $stepId, CapabilityToken $token, StepCompletePayload $payload, stdClass $structuredOutput): CompletionOutcome
    {
        // Defence in depth: the controller checked the JWT claim; the row must agree (D1).
        if ($token->step_id !== $stepId) {
            throw new InvalidArgumentException('The capability token does not belong to this step.');
        }

        // Validation is pure and may be slow: done before any row lock (review M6). The loaded
        // definition version is authoritative; nothing environment-dependent is re-checked (M5).
        // A definition that cannot be loaded never loses the costs (re-review L6).
        // The pre-approval checks (p3.qa) also run here, before any lock: they read files and call the render service.
        [$definition, $errors, $check] = $this->scope->runAsOwner(function () use ($stepId, $structuredOutput): array {
            $step = RunStep::query()->findOrFail($stepId);
            try {
                $definition = $this->definitions->stepFor($step);
            } catch (InvalidArgumentException) {
                return [null, [], null];
            }
            $errors = StructuredOutputSchema::validate($structuredOutput, $definition->envelopeSchema());
            $kind = $definition->approvalKind();
            $check = $errors === [] && $kind !== null && $step->stepStatus() === StepStatus::Running ? $this->preApproval->evaluate($stepId, $kind) : null;

            return [$definition, $errors, $check];
        });

        $outcome = DB::transaction(fn (): CompletionOutcome => $this->scope->runAsOwner(function () use ($stepId, $token, $payload, $structuredOutput, $definition, $errors, $check): CompletionOutcome {
            $step = RunStep::query()->lockForUpdate()->findOrFail($stepId);
            $current = $step->session_id !== null && hash_equals($step->session_id, $payload->sessionId);
            $adoptedWhileStarting = false;

            if (! $current) {
                // A session of an earlier start of this row (re-review M1): its spend is real and
                // is recorded, but it never finishes the step or releases the current reservation.
                $earlier = StepSession::startOf($step, $payload->sessionId);
                if ($earlier !== null && $earlier < $step->start_count) {
                    $this->costs->handle($step, $payload);

                    return CompletionOutcome::notRunning($step->status);
                }
                if ($step->session_id !== null) {
                    return CompletionOutcome::sessionMismatch($step->status);
                }
                // The session id is data (D1). A completion may arrive before Laravel stored the
                // start's session: adopt it, but only for a token issued for the current start.
                if (! in_array($step->stepStatus(), [StepStatus::Running, StepStatus::Cancelled], true)) {
                    return CompletionOutcome::sessionPending($step->status);
                }
                if ($step->started_at === null || $token->created_at === null || $token->created_at->lessThan($step->started_at)) {
                    return CompletionOutcome::sessionMismatch($step->status);
                }
                $adoptedWhileStarting = $step->isStarting();
                $step->update(['session_id' => $payload->sessionId]);
                StepSession::remember($step, $payload->sessionId);
            }

            $this->costs->handle($step, $payload);
            if ($step->reservation_released_at === null) {
                $step->update(['reservation_released_at' => CarbonImmutable::now()]);
            }

            if ($step->stepStatus() === StepStatus::Running) {
                if ($definition === null) {
                    $this->block->handle($step->refresh(), 'policy', "Step {$step->key} has no loaded definition; its result could not be checked", ['error' => 'definition_missing']);

                    return CompletionOutcome::blocked();
                }

                return $this->finish($step->refresh(), $payload, $structuredOutput, $definition, $errors, $adoptedWhileStarting, $check);
            }

            return match ($step->stepStatus()) {
                StepStatus::Completed => CompletionOutcome::completed(),
                StepStatus::Failed => CompletionOutcome::invalidOutput(self::storedErrors($step)),
                default => CompletionOutcome::notRunning($step->status),
            };
        }));

        if ($outcome->stepStatus === StepStatus::Completed->value) {
            DB::afterCommit(fn () => DispatchReadySteps::dispatch());
        }

        return $outcome;
    }

    /**
     * W3 version 2 (p4.calendar): the plan's `checks` are the result of code, not a claim of the model. The model wrote
     * `pending_code_check`; the stored output carries the contract check against the ledger and an honest capacity state.
     *
     * @param  mixed  $output  the decoded structured output
     */
    private function replacePlanChecks(RunStep $step, WorkflowRun $run, mixed $output): void
    {
        if ($run->definition_key !== 'monthly_plan' || $run->definition_version < 2 || $run->client_id === null || ! in_array($step->key, ['plan', 'finalize'], true) || ! is_array($output) || ! is_array($output['output'] ?? null)) {
            return;
        }
        $content = $output['output'];
        $artifactId = $content['plan_artifact_id'] ?? null;
        if (! array_key_exists('items', $content) && is_string($artifactId)) {
            // The finalize step reports the artifact it submitted; the plan is read from the stored row.
            $stored = Artifact::query()->where('client_id', $run->client_id)->where('kind', 'strategy')->find($artifactId);
            $content = $stored === null ? [] : $stored->content;
        }
        $checks = app(PlanChecks::class)->evaluate($run->client_id, $content);
        DB::update("update run_steps set output = jsonb_set(output, '{output,checks}', ?::jsonb) where id = ?", [json_encode($checks, JSON_THROW_ON_ERROR), $step->id]);
    }

    /** @param array<string, list<string>> $errors */
    private function finish(RunStep $step, StepCompletePayload $payload, stdClass $structuredOutput, StepDefinition $definition, array $errors, bool $adoptedWhileStarting, ?PreApprovalResult $check): CompletionOutcome
    {
        if ($adoptedWhileStarting) {
            // The start's answer has not arrived yet; the office still sees the start first.
            $this->recordEvent->handle(StartReadySteps::startedEvent($step, null));
            if (($review = ReviewEvents::requested($step)) !== null) {
                $this->recordEvent->handle($review);
            }
        }
        if ($errors !== []) {
            $this->fail->handle($step->id, 'invalid_output', 'invalid_output', "Step {$step->key} returned output that does not match its schema", ['errors' => $errors]);

            return CompletionOutcome::invalidOutput($errors);
        }

        if ($check?->status === 'error') {
            // A check that could not run is not a failed check: no revision round is used, a person looks (rule 9).
            $this->block->handle($step, 'policy', "The pre-approval checks of {$step->key} could not run", ['error' => 'checks_unavailable', 'detail' => mb_substr($check->note, 0, 500)]);

            return CompletionOutcome::checksUnavailable();
        }
        $run = WorkflowRun::query()->lockForUpdate()->findOrFail($step->run_id);
        $now = CarbonImmutable::now();
        $kind = $definition->approvalKind();
        if ($check?->status === 'fail' && $kind !== null) {
            return $this->reviseAfterFailedCheck($step, $run, $payload, $structuredOutput, $definition, $kind, $check);
        }
        $step->transitionTo(StepStatus::Completed, ['turns' => $payload->numTurns, 'finished_at' => $now, 'awaiting_approval_kind' => $kind]);
        // Stored from the decoded objects, so `{}` stays an object in jsonb.
        DB::update('update run_steps set output = ?::jsonb where id = ?', [json_encode($structuredOutput, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $step->id]);
        $this->replacePlanChecks($step, $run, $payload->structuredOutput);
        DB::update('update capability_tokens set revoked_at = ? where step_id = ? and revoked_at is null', [$now->utc()->format('Y-m-d H:i:s.u\Z'), $step->id]);
        $step->refresh();

        $handoffs = $this->writeHandoffs($step, $payload->structuredOutput);
        $runEvent = $this->advanceRun($run, $kind);
        // The owed approval's row, in the same transaction as the marker (p1.approval).
        $approvalEvent = $kind === null ? null : $this->openApproval->handle($step, $kind)[1];

        $clientId = $step->client_id === null ? null : ClientId::fromString($step->client_id);
        $this->recordEvent->handle(new EventData(
            type: EventType::StepCompleted,
            actor: 'system',
            summary: "Step {$step->key} completed by {$step->role_key}",
            source: EventSource::Laravel,
            payload: ['cost_usd_estimate' => (string) $step->cost_usd, 'turns' => $payload->numTurns, 'attempt' => $step->attempt, 'confidence' => $payload->structuredOutput['confidence'] ?? null],
            runId: $step->run_id,
            stepId: $step->id,
            roleKey: $step->role_key,
            clientId: $clientId,
            id: EventIds::for("step:{$step->id}", 'completed'),
        ));
        // A consulted child step answers its consultation in the same transaction (p2.engine_full).
        $this->consultations->answered($step, $payload->structuredOutput);
        if ($kind !== null) {
            // The durable "approval owed" fact (D3), whatever the run's status.
            $this->recordEvent->handle(new EventData(
                type: EventType::StepAwaitingApproval,
                actor: 'system',
                summary: mb_substr("Step {$step->key} waits for approval ({$kind})", 0, 200),
                source: EventSource::Laravel,
                payload: ['step_id' => $step->id, 'kind' => $kind],
                runId: $step->run_id,
                stepId: $step->id,
                roleKey: $step->role_key,
                clientId: $clientId,
                id: EventIds::for("step:{$step->id}", 'awaiting_approval'),
            ));
        }
        if ($approvalEvent !== null) {
            $this->recordEvent->handle($approvalEvent);
        }
        if (($reviewDone = ReviewEvents::completed($step, $payload->structuredOutput)) !== null) {
            $this->recordEvent->handle($reviewDone);
        }
        foreach ($handoffs as [$handoff, $to]) {
            $this->recordEvent->handle(new EventData(
                type: EventType::HandoffCreated,
                actor: 'system',
                summary: "Handoff {$step->key} → {$to->key}",
                source: EventSource::Laravel,
                payload: ['handoff_id' => $handoff->id, 'from_step' => $step->id, 'to_step' => $to->id, 'from_role' => $step->role_key, 'to_role' => $to->role_key, 'summary' => mb_substr($handoff->summary, 0, 500), 'artifact_ids' => $handoff->artifact_ids],
                runId: $step->run_id,
                stepId: $step->id,
                roleKey: $step->role_key,
                clientId: $clientId,
                id: EventIds::for("handoff:{$step->id}:{$to->id}", 'created'),
            ));
        }
        if ($runEvent !== null) {
            $this->recordEvent->handle($runEvent);
        }

        return CompletionOutcome::completed();
    }

    /**
     * A failed pre-approval check: the step's work is recorded (completed, no approval owed), the platform asks for a
     * revision with the readable findings, and the revision rounds of the step apply (OpenAutomaticRevision).
     */
    private function reviseAfterFailedCheck(RunStep $step, WorkflowRun $run, StepCompletePayload $payload, stdClass $structuredOutput, StepDefinition $definition, string $kind, PreApprovalResult $check): CompletionOutcome
    {
        $now = CarbonImmutable::now();
        $step->transitionTo(StepStatus::Completed, ['turns' => $payload->numTurns, 'finished_at' => $now, 'awaiting_approval_kind' => null]);
        DB::update('update run_steps set output = ?::jsonb where id = ?', [json_encode($structuredOutput, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $step->id]);
        DB::update('update capability_tokens set revoked_at = ? where step_id = ? and revoked_at is null', [$now->utc()->format('Y-m-d H:i:s.u\Z'), $step->id]);
        $step->refresh();

        $max = $definition->maxRevisions();
        $revision = $this->autoRevision->handle($step, $kind, 'qa', $check->note, $max, $check->detail);
        $clientId = $step->client_id === null ? null : ClientId::fromString($step->client_id);
        $this->recordEvent->handle(new EventData(
            type: EventType::StepCompleted,
            actor: 'system',
            summary: "Step {$step->key} completed by {$step->role_key}",
            source: EventSource::Laravel,
            payload: ['cost_usd_estimate' => (string) $step->cost_usd, 'turns' => $payload->numTurns, 'attempt' => $step->attempt, 'confidence' => $payload->structuredOutput['confidence'] ?? null],
            runId: $step->run_id,
            stepId: $step->id,
            roleKey: $step->role_key,
            clientId: $clientId,
            id: EventIds::for("step:{$step->id}", 'completed'),
        ));
        foreach ($revision['events'] as $event) {
            $this->recordEvent->handle($event);
        }
        if ($revision['limit_reached']) {
            $this->block->handle($revision['retry'], 'human', "Revision limit reached for {$step->key} ({$max} allowed): automatic checks still fail, a person decides", ['approval_id' => $revision['approval']->id, 'revision_limit' => $max, 'source' => 'qa']);
        }

        return CompletionOutcome::completed();
    }

    /**
     * One handoff per dependent step, carrying the summary for the next role and the artifact ids
     * cited as evidence.
     *
     * @param  array<string, mixed>  $output
     * @return list<array{0: Handoff, 1: RunStep}>
     */
    private function writeHandoffs(RunStep $step, array $output): array
    {
        $artifactIds = [];
        foreach (is_array($output['evidence'] ?? null) ? $output['evidence'] : [] as $item) {
            if (is_array($item) && ($item['kind'] ?? null) === 'artifact' && is_string($item['id'] ?? null)) {
                $artifactIds[] = $item['id'];
            }
        }
        $summary = is_string($output['summary_for_next_role'] ?? null) ? $output['summary_for_next_role'] : '';

        $written = [];
        $dependents = RunStep::query()->whereIn('id', DB::table('step_dependencies')->where('depends_on_step_id', $step->id)->select('step_id'))->orderBy('created_at')->get();
        foreach ($dependents as $to) {
            Handoff::query()->insertOrIgnore([
                'id' => EventIds::for("handoff:{$step->id}:{$to->id}", 'row'),
                'run_id' => $step->run_id,
                'client_id' => $step->client_id,
                'from_step_id' => $step->id,
                'to_step_id' => $to->id,
                'summary' => $summary,
                'artifact_ids' => json_encode(array_values(array_unique($artifactIds)), JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $written[] = [Handoff::query()->where('from_step_id', $step->id)->where('to_step_id', $to->id)->firstOrFail(), $to];
        }

        return $written;
    }

    /**
     * The run's next state after a step completed; returns `run.completed` when it finished. A
     * gated step moves a running run to `awaiting_approval`; in any other status the run stays as
     * it is and the step's own marker holds its dependents (D3).
     */
    private function advanceRun(WorkflowRun $run, ?string $approvalKind): ?EventData
    {
        if ($run->runStatus() !== RunStatus::Running) {
            return null; // blocked by another step, or already decided: the owner's call
        }
        if ($approvalKind !== null) {
            $run->transitionTo(RunStatus::AwaitingApproval);

            return null;
        }
        // Every step key's latest attempt must be completed, with no approval owed.
        $open = DB::selectOne(
            "select count(*) as n from (select distinct on (key) status, awaiting_approval_kind from run_steps where run_id = ? and consultation_id is null order by key, attempt desc) latest
             where status <> 'completed' or awaiting_approval_kind is not null",
            [$run->id],
        )->n;
        if ((int) $open > 0) {
            return null;
        }
        $run->transitionTo(RunStatus::Completed, ['finished_at' => CarbonImmutable::now()]);

        return new EventData(
            type: EventType::RunCompleted,
            actor: 'system',
            summary: "Run {$run->definition_key} completed",
            source: EventSource::Laravel,
            payload: ['workflow' => $run->definition_key, 'cost_usd_estimate' => (string) $run->refresh()->cost_usd],
            runId: $run->id,
            clientId: $run->client_id === null ? null : ClientId::fromString($run->client_id),
            id: EventIds::for("run:{$run->id}", 'completed'),
        );
    }

    /** @return array<string, list<string>> */
    private static function storedErrors(RunStep $step): array
    {
        return StructuredOutputSchema::normalizeErrors($step->error['errors'] ?? null);
    }
}
