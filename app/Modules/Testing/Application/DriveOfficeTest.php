<?php

declare(strict_types=1);

namespace App\Modules\Testing\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Events\Application\ConsumeAgentEvents;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Application\EnforceStepBudget;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Contracts\StepCompletePayload;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Testing\Domain\OfficeTestRefused;
use App\Modules\Testing\Domain\OfficeTestResult;
use App\Modules\Workflows\Application\BlockStep;
use App\Modules\Workflows\Application\BuildContextPack;
use App\Modules\Workflows\Application\CancelRun;
use App\Modules\Workflows\Application\CompleteStep;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\QueueReadySteps;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\Handoff;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\StepSession;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The local office test (docs/API-CONTRACTS.md A.1): plays the agent service and the dispatcher
 * for runs of `testing_*` definitions, one transition per call, through the engine's own actions,
 * so rows, events and the office snapshot agree. It never calls the agent service, never writes a
 * lifecycle event the engine would not write, and refuses any run that is not a testing run.
 */
final readonly class DriveOfficeTest
{
    public const DEFINITION = 'testing_office';

    public const CLIENT_NAME = 'Office e2e';

    public const CLIENT_SLUG = 'office-e2e';

    /** Reasons a test may block a step with; `paused` comes only from the real pause. */
    public const BLOCK_REASONS = ['budget', 'policy', 'recovery', 'human'];

    public function __construct(
        private DatabaseScope $scope,
        private LoadWorkflowDefinitions $load,
        private WorkflowDefinitions $definitions,
        private StartWorkflowRun $startRun,
        private QueueReadySteps $queueReady,
        private EnforceStepBudget $budget,
        private BuildContextPack $contextPacks,
        private IssueCapabilityToken $tokens,
        private RecordEvent $recordEvent,
        private ConsumeAgentEvents $agentEvents,
        private BlockStep $block,
        private CompleteStep $complete,
        private CancelRun $cancel,
    ) {}

    /** @param array<string, mixed> $input validated by the controller */
    public function handle(array $input, string $idempotencyKey, User $user): OfficeTestResult
    {
        return match ($input['action']) {
            'run.create' => $this->createRun($idempotencyKey, $user),
            'step.queue' => $this->queueStep(self::str($input, 'run_id'), self::str($input, 'step')),
            'step.start' => $this->startStep(self::str($input, 'step_id'), is_string($input['model'] ?? null) ? $input['model'] : null),
            'tool.invoke' => $this->invokeTool(self::str($input, 'step_id'), self::str($input, 'tool'), ($input['ok'] ?? true) !== false, is_int($input['duration_ms'] ?? null) ? $input['duration_ms'] : null, $idempotencyKey),
            'step.block' => $this->blockStep(self::str($input, 'step_id'), self::str($input, 'reason_code'), is_string($input['summary'] ?? null) ? $input['summary'] : null),
            'step.complete' => $this->completeStep(self::str($input, 'step_id'), is_string($input['summary_for_next_role'] ?? null) ? $input['summary_for_next_role'] : null, is_string($input['note'] ?? null) ? $input['note'] : null),
            'handoff.create' => $this->handoff(self::str($input, 'from_step_id'), self::str($input, 'to_step_id')),
            'run.complete' => $this->completedRun(self::str($input, 'run_id')),
            'run.cancel' => $this->cancelRun(self::str($input, 'run_id'), $user),
            default => throw new OfficeTestRefused('invalid_input', 'Unknown action.', 422),
        };
    }

    private function createRun(string $idempotencyKey, User $user): OfficeTestResult
    {
        $client = $this->scope->runAsOwner(function (): Client {
            // The normal loader, pointed at the testing directory (never loaded by orbit:workflows:load).
            $this->load->handle(database_path('workflows/testing'));

            return Client::query()->firstOrCreate(['slug' => self::CLIENT_SLUG], [
                'name' => self::CLIENT_NAME,
                'sector' => 'testing',
                'city' => 'Erbil',
                'languages' => ['en'],
                'status' => 'active',
                'timezone' => 'Asia/Baghdad',
            ]);
        });
        $run = $this->startRun->handleTesting(self::DEFINITION, $client, ['kind' => 'office_test'], "testing-office:{$idempotencyKey}", "user:{$user->id}", $user->id);

        return new OfficeTestResult($this->seqOf(EventIds::for("run:{$run->id}", 'created')), $run->id);
    }

    private function queueStep(string $runId, string $key): OfficeTestResult
    {
        $run = $this->testingRun($runId);
        $step = $this->scope->runAsOwner(fn (): ?RunStep => RunStep::query()->where('run_id', $run->id)->where('key', $key)->orderByDesc('attempt')->first())
            ?? throw OfficeTestRefused::notFound('Step');
        if ($step->stepStatus() === StepStatus::Pending && ! $this->queueReady->queueIfReady($step->id)) {
            // False also when another writer (the dispatcher's own promotion) held the row: wait for
            // its lock, then decide on what is stored (queueIfReady re-checks under our lock).
            $queued = DB::transaction(fn (): bool => $this->scope->runAsOwner(function () use ($step): bool {
                $locked = RunStep::query()->lockForUpdate()->findOrFail($step->id);

                return $locked->stepStatus() !== StepStatus::Pending || $this->queueReady->queueIfReady($locked->id);
            }));
            if (! $queued) {
                throw new OfficeTestRefused('inputs_open', "Step {$key} still waits for its input steps.");
            }
        }
        $step = $this->scope->runAsOwner(fn (): RunStep => $step->refresh());
        if ($step->stepStatus() !== StepStatus::Queued) {
            throw new OfficeTestRefused('illegal_transition', "Step {$key} is {$step->status}, not queued.");
        }

        return new OfficeTestResult($this->latestSeq($step->id, EventType::StepQueued), $run->id, $step->id);
    }

    /**
     * What the dispatcher and the agent's ack do for one step, in one transaction (the budget gate
     * nests as a savepoint): the AI pause under a share lock, the budget gate (queued → running with
     * the reservation), the run to running, the context pack, a step-bound token, and the session
     * id stored with `step.started`. A step is therefore never left starting (running with no
     * session). Replays find the step already running on its test session.
     */
    private function startStep(string $stepId, ?string $model): OfficeTestResult
    {
        $step = $this->testingStep($stepId);
        if ($step->stepStatus() === StepStatus::Running && $step->session_id === self::sessionId($step)) {
            return new OfficeTestResult($this->seqOf(EventIds::for($step->startKey(), 'started')), $step->run_id, $step->id);
        }
        if ($step->stepStatus() !== StepStatus::Queued) {
            throw new OfficeTestRefused('illegal_transition', "Step {$step->key} is {$step->status}, not queued.");
        }
        $definition = $this->scope->runAsOwner(function () use ($step) {
            $run = WorkflowRun::query()->findOrFail($step->run_id);

            return $this->definitions->find($run->definition_key, $run->definition_version)->step($step->key);
        });

        $outcome = DB::transaction(fn (): RunStep|string => $this->scope->runAsOwner(function () use ($stepId, $definition, $model): RunStep|string {
            $step = RunStep::query()->lockForUpdate()->findOrFail($stepId);
            if (self::pausedLocked()) {
                return 'paused';
            }
            if (! $this->budget->startIfWithinBudget($step, $definition->maxBudgetUsd, $definition->imageBudgetUsd)) {
                return 'blocked'; // the block is committed with this transaction
            }
            $step->refresh();
            $run = WorkflowRun::query()->lockForUpdate()->findOrFail($step->run_id);
            if ($run->runStatus() === RunStatus::Queued) {
                $run->transitionTo(RunStatus::Running, ['started_at' => CarbonImmutable::now()]);
            }
            $pack = $this->contextPacks->handle($step, $definition);
            $this->tokens->handle(
                clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
                roleKey: $step->role_key,
                scopes: $definition->tokenScopes(),
                runId: $step->run_id,
                stepId: $step->id,
                imageBudgetUsd: bcadd($definition->imageBudgetUsd->amount, '0', 4),
            );
            $session = self::sessionId($step);
            $step->update(['context_pack_id' => $pack->id, 'start_attempts' => $step->start_attempts + 1, 'session_id' => $session, 'heartbeat_at' => CarbonImmutable::now()]);
            StepSession::remember($step, $session);
            $this->recordEvent->handle(StartReadySteps::startedEvent($step, $model ?? $definition->model));

            return $step;
        }));
        if (is_string($outcome)) {
            throw $outcome === 'paused'
                ? new OfficeTestRefused('ai_paused', 'AI work is paused; nothing starts until the owner resumes.')
                : new OfficeTestRefused('step_blocked', "Step {$step->key} did not fit its budget and was blocked.");
        }

        return new OfficeTestResult($this->seqOf(EventIds::for($outcome->startKey(), 'started')), $outcome->run_id, $outcome->id);
    }

    /** A PostToolUse entry as the agent service writes it, through the consumer's trust checks. */
    private function invokeTool(string $stepId, string $tool, bool $ok, ?int $durationMs, string $idempotencyKey): OfficeTestResult
    {
        $step = $this->runningStep($stepId);
        $event = $this->agentEvents->recordEntry(['event' => json_encode([
            'id' => EventIds::for("office-test:{$idempotencyKey}", 'tool.invoked'),
            'type' => EventType::ToolInvoked->value,
            'occurred_at' => CarbonImmutable::now()->toIso8601ZuluString('microsecond'),
            'run_id' => $step->run_id,
            'step_id' => $step->id,
            'session_id' => $step->session_id,
            'actor' => "role:{$step->role_key}",
            'summary' => mb_substr("Tool {$tool} ".($ok ? 'returned' : 'failed'), 0, 200),
            'payload' => ['tool' => $tool, 'ok' => $ok, 'duration_ms' => $durationMs],
            'source' => EventSource::AgentSdkHook->value,
        ], JSON_THROW_ON_ERROR)]);

        return new OfficeTestResult($event->seq, $step->run_id, $step->id);
    }

    /**
     * BlockStep on a queued or running step. A running step's test session ends with the block: its
     * tokens are revoked and, since a test session never spends, its reservation is released (what
     * PauseRunningSteps and the dispatcher's release of an unstarted step do).
     */
    private function blockStep(string $stepId, string $reason, ?string $summary): OfficeTestResult
    {
        $this->testingStep($stepId);
        $blocker = DB::transaction(fn (): Blocker => $this->scope->runAsOwner(function () use ($stepId, $reason, $summary): Blocker {
            $step = RunStep::query()->lockForUpdate()->findOrFail($stepId);
            if (! in_array($step->stepStatus(), [StepStatus::Queued, StepStatus::Running, StepStatus::Blocked], true)) {
                throw new OfficeTestRefused('illegal_transition', "Step {$step->key} is {$step->status}; only queued or running steps can be blocked.");
            }
            if ($step->stepStatus() === StepStatus::Blocked) {
                // Only a replay of the same block is accepted (BlockStep keeps one open blocker per reason).
                $open = Blocker::query()->where('step_id', $step->id)->where('reason_code', $reason)->whereNull('resolved_at')->exists();
                if (! $open) {
                    throw new OfficeTestRefused('illegal_transition', "Step {$step->key} is blocked; only queued or running steps can be blocked.");
                }
            }
            if ($step->stepStatus() === StepStatus::Running) {
                $now = CarbonImmutable::now();
                DB::update('update capability_tokens set revoked_at = ? where step_id = ? and revoked_at is null', [$now->utc()->format('Y-m-d H:i:s.u\Z'), $step->id]);
                if ($step->max_budget_usd !== null && $step->reservation_released_at === null) {
                    $step->update(['reservation_released_at' => $now]);
                }
            }

            return $this->block->handle($step, $reason, $summary ?? "Office test: step {$step->key} blocked ({$reason})", ['office_test' => true]);
        }));
        $seq = $this->scope->runAsOwner(fn (): mixed => Event::query()->where('step_id', $stepId)->where('type', EventType::StepBlocked->value)
            ->whereRaw("payload->>'blocker_id' = ?", [$blocker->id])->value('seq'));

        return new OfficeTestResult((int) $seq, $blocker->run_id, $blocker->step_id);
    }

    /**
     * The agent's completion report: the step's own token and session, zero spend, and an envelope
     * valid against the step's schema, through CompleteStep (handoffs, run completion).
     */
    private function completeStep(string $stepId, ?string $summary, ?string $note): OfficeTestResult
    {
        $step = $this->testingStep($stepId);
        $completedSeq = fn (): int => $this->seqOf(EventIds::for("step:{$step->id}", 'completed'));
        if ($step->stepStatus() === StepStatus::Completed) {
            return new OfficeTestResult($completedSeq(), $step->run_id, $step->id);
        }
        $step = $this->runningStep($stepId);
        $token = $this->scope->runAsOwner(fn (): ?CapabilityToken => CapabilityToken::query()->where('step_id', $step->id)->orderByDesc('created_at')->first())
            ?? throw new OfficeTestRefused('step_not_running', "Step {$step->key} has no capability token.");
        $output = [
            'summary_for_next_role' => $summary ?? "Office test: {$step->key} done",
            'output' => ['note' => $note ?? "Office test output of {$step->key}"],
            'evidence' => [],
            'confidence' => 'high',
            'open_questions' => [],
            'requests' => [],
        ];
        $payload = StepCompletePayload::fromArray([
            'structured_output' => $output,
            'model_usage' => [],
            'usage' => [],
            'total_cost_usd_estimate' => 0,
            'num_turns' => 1,
            'session_id' => (string) $step->session_id,
        ]);
        $outcome = $this->complete->handle($step->id, $token, $payload, json_decode((string) json_encode($output, JSON_THROW_ON_ERROR), false, 64, JSON_THROW_ON_ERROR));
        if ($outcome->status !== 200) {
            throw new OfficeTestRefused($outcome->code ?? 'refused', $outcome->message, $outcome->status);
        }

        return new OfficeTestResult($completedSeq(), $step->run_id, $step->id);
    }

    /** Handoffs are written only when the from step completes; this names the one written then. */
    private function handoff(string $fromStepId, string $toStepId): OfficeTestResult
    {
        $from = $this->testingStep($fromStepId);
        $to = $this->testingStep($toStepId);
        $depends = $this->scope->runAsOwner(fn (): bool => DB::table('step_dependencies')->where('step_id', $to->id)->where('depends_on_step_id', $from->id)->exists());
        if ($to->run_id !== $from->run_id || ! $depends) {
            throw new OfficeTestRefused('invalid_input', 'to_step_id does not take input from from_step_id.', 422);
        }
        if ($from->stepStatus() !== StepStatus::Completed) {
            throw new OfficeTestRefused('from_step_not_completed', "Step {$from->key} is {$from->status}; its handoffs are written when it completes.");
        }
        $this->scope->runAsOwner(fn (): Handoff => Handoff::query()->where('from_step_id', $from->id)->where('to_step_id', $to->id)->firstOrFail());

        return new OfficeTestResult($this->seqOf(EventIds::for("handoff:{$from->id}:{$to->id}", 'created')), $from->run_id, $to->id);
    }

    /** Runs complete only through CompleteStep; this names the completion. */
    private function completedRun(string $runId): OfficeTestResult
    {
        $run = $this->testingRun($runId);
        if ($run->runStatus() !== RunStatus::Completed) {
            throw new OfficeTestRefused('run_not_completed', "Run is {$run->status}; it completes when its last step does.");
        }

        return new OfficeTestResult($this->seqOf(EventIds::for("run:{$run->id}", 'completed')), $run->id);
    }

    private function cancelRun(string $runId, User $user): OfficeTestResult
    {
        $run = $this->testingRun($runId);
        if ($run->runStatus() === RunStatus::Completed) {
            throw new OfficeTestRefused('illegal_transition', 'Run is completed.');
        }
        $this->cancel->handle($run->id, "user:{$user->id}", $user->id, 'office test cleanup');

        return new OfficeTestResult($this->seqOf(EventIds::for("run:{$run->id}", 'cancelled')), $run->id);
    }

    private function testingRun(string $runId): WorkflowRun
    {
        $run = $this->scope->runAsOwner(fn (): ?WorkflowRun => WorkflowRun::query()->find(strtolower($runId)));
        if ($run === null || ! str_starts_with($run->definition_key, WorkflowDefinition::TESTING_PREFIX)) {
            throw OfficeTestRefused::notFound('Testing run');
        }

        return $run;
    }

    private function testingStep(string $stepId): RunStep
    {
        $step = $this->scope->runAsOwner(fn (): ?RunStep => RunStep::query()->find(strtolower($stepId)));
        if ($step === null) {
            throw OfficeTestRefused::notFound('Testing step');
        }
        $this->testingRun($step->run_id);

        return $step;
    }

    private function runningStep(string $stepId): RunStep
    {
        $step = $this->testingStep($stepId);
        if ($step->stepStatus() !== StepStatus::Running || $step->session_id === null) {
            throw new OfficeTestRefused('step_not_running', "Step {$step->key} is {$step->status}, not running.");
        }

        return $step;
    }

    /** The AI pause flag under a share lock, as the dispatcher reads it; inside a transaction. */
    private static function pausedLocked(): bool
    {
        SystemFlag::query()->insertOrIgnore(['key' => 'ai_paused', 'value' => json_encode(['paused' => false]), 'created_at' => now(), 'updated_at' => now()]);

        return (bool) (SystemFlag::query()->whereKey('ai_paused')->sharedLock()->first()?->value['paused'] ?? false);
    }

    /** The session id the test stands in for, one per start of the row. */
    private static function sessionId(RunStep $step): string
    {
        return "office-test:{$step->id}:{$step->start_count}";
    }

    private function seqOf(string $eventId): int
    {
        $seq = $this->scope->runAsOwner(fn (): mixed => Event::query()->where('id', $eventId)->value('seq'));
        if ($seq === null) {
            throw new OfficeTestRefused('event_missing', 'The engine recorded no event for this action.', 500);
        }

        return (int) $seq;
    }

    private function latestSeq(string $stepId, EventType $type): int
    {
        $seq = $this->scope->runAsOwner(fn (): mixed => Event::query()->where('step_id', $stepId)->where('type', $type->value)->max('seq'));
        if ($seq === null) {
            throw new OfficeTestRefused('event_missing', 'The engine recorded no event for this action.', 500);
        }

        return (int) $seq;
    }

    /** @param array<string, mixed> $input */
    private static function str(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        if (! is_string($value)) {
            throw new OfficeTestRefused('invalid_input', "{$key} is required.", 422);
        }

        return $value;
    }
}
