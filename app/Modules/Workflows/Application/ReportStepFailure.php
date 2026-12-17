<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Costs\Application\RecordStepCompletionCosts;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Shared\Contracts\StepFailPayload;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\StepSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Handles `POST /internal/v1/steps/{id}/fail` (docs/API-CONTRACTS.md section C.1): the agent's
 * report that a session ended without a valid result (turn or budget limit, SDK error, deadline,
 * interrupt, heartbeat stop).
 *
 * Same session rules as CompleteStep: a null current session is adopted when the token was issued
 * for the current start; a session of an earlier start records its costs and gets
 * `step_not_running`; a different stored session is a mismatch. When `spend_known`, the costs are
 * recorded and the reservation released first; otherwise the reservation stays open (unknown
 * spend, rule 7). Then, by reason (the agent service's C.1 table):
 * - failing reasons: a running step of the current start fails with an open blocker the owner can
 *   read (FailStep) and `step.failed {error_class: <reason>}`; `max_budget` is a `budget` blocker,
 *   the rest `policy`, each with a plain-language message. Never `invalid_output`: no output was
 *   judged.
 * - `shutdown`, `agent_restart`, `heartbeat_stop`, `interrupted`: the step is never touched, because
 *   recovery (shutdown, agent_restart) or the action that stopped the session (heartbeat answer,
 *   interrupt) owns it. `agent_restart` arrives about 150 s after a crash, after recovery acted, so
 *   touching the step then would race. The answer is `recorded`; `heartbeat_stop` and
 *   `interrupted` for a step that is no longer running get 409 `step_not_running`.
 * No agent text (`detail`, `errors`) reaches an event (security review M4).
 * Idempotent per (step, session): cost rows are keyed by session and a replay finds the step
 * already ended by that report.
 */
final readonly class ReportStepFailure
{
    /** Reasons that report spend only: the step's state belongs to recovery or to whoever stopped it. */
    public const RECORD_ONLY_REASONS = ['shutdown', 'agent_restart', 'heartbeat_stop', 'interrupted'];

    /** Of those, the ones answered `recorded` whatever the step's state now is. */
    public const RECORDED_ANY_STATE = ['shutdown', 'agent_restart'];

    /** What the owner reads on the blocker, per agent reason. */
    public const MESSAGES = [
        'max_turns' => 'The role used all its turns without finishing.',
        'max_budget' => 'The role reached its step budget before finishing.',
        'structured_output_retries' => 'The role could not produce its result in the required format.',
        'no_structured_output' => 'The role finished without a result.',
        'execution_error' => 'The agent session failed with an error.',
        'tools_unavailable' => 'The tools the role needs were not available.',
        'deadline' => 'The step ran past its time limit.',
    ];

    public function __construct(private DatabaseScope $scope, private RecordStepCompletionCosts $costs, private FailStep $fail, private RecordEvent $recordEvent) {}

    /**
     * @throws ModelNotFoundException
     * @throws IdempotencyConflict
     */
    public function handle(string $stepId, CapabilityToken $token, StepFailPayload $payload): CompletionOutcome
    {
        if ($token->step_id !== $stepId) {
            throw new InvalidArgumentException('The capability token does not belong to this step.');
        }
        $session = $payload->sessionId();

        return DB::transaction(fn (): CompletionOutcome => $this->scope->runAsOwner(function () use ($stepId, $token, $payload, $session): CompletionOutcome {
            $step = RunStep::query()->lockForUpdate()->findOrFail($stepId);
            $current = $step->session_id !== null && hash_equals($step->session_id, $session);
            if (! $current) {
                $earlier = StepSession::startOf($step, $session);
                if ($earlier !== null && $earlier < $step->start_count) {
                    if ($payload->spendKnown) {
                        $this->costs->handle($step, $payload->costs);
                    }

                    return CompletionOutcome::notRunning($step->status);
                }
                if ($step->session_id !== null) {
                    return CompletionOutcome::sessionMismatch($step->status);
                }
                if (! in_array($step->stepStatus(), [StepStatus::Running, StepStatus::Cancelled], true)) {
                    return CompletionOutcome::sessionPending($step->status);
                }
                if ($step->started_at === null || $token->created_at === null || $token->created_at->lessThan($step->started_at)) {
                    return CompletionOutcome::sessionMismatch($step->status);
                }
                $wasStarting = $step->isStarting();
                $step->update(['session_id' => $session]);
                StepSession::remember($step, $session);
                if ($wasStarting) {
                    // The start's answer has not arrived yet; the office still sees the start first.
                    $this->recordEvent->handle(StartReadySteps::startedEvent($step->refresh(), null));
                }
            }

            if ($payload->spendKnown) {
                $this->costs->handle($step, $payload->costs);
                if ($step->reservation_released_at === null) {
                    $step->update(['reservation_released_at' => CarbonImmutable::now()]);
                }
            }

            $detail = [
                'agent_reason' => $payload->reason,
                'detail' => $payload->detail,
                'errors' => $payload->errors,
                'spend_known' => $payload->spendKnown,
                'turns' => $payload->costs->numTurns,
            ];
            $running = $step->refresh()->stepStatus() === StepStatus::Running;
            if (in_array($payload->reason, self::RECORD_ONLY_REASONS, true)) {
                return $running || in_array($payload->reason, self::RECORDED_ANY_STATE, true)
                    ? CompletionOutcome::recorded()
                    : CompletionOutcome::notRunning($step->status);
            }
            if ($running) {
                $message = self::MESSAGES[$payload->reason] ?? 'The agent session ended without a result.';
                $this->fail->handle($step->id, $payload->reason, $payload->reason === 'max_budget' ? 'budget' : 'policy', mb_substr("Step {$step->key}: {$message}", 0, 200), ['message' => $message] + $detail);

                return CompletionOutcome::failed();
            }

            // A replay by the session that failed it answers the same; anything else is not running.
            return $step->stepStatus() === StepStatus::Failed && ($step->error['agent_reason'] ?? null) === $payload->reason
                ? CompletionOutcome::failed()
                : CompletionOutcome::notRunning($step->status);
        }));
    }
}
