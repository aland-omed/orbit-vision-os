<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Costs\Domain\Usd;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Policy\Application\EnforceStepBudget;
use App\Modules\Policy\Application\ExecutionReservations;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Application\OptionalImagery;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Roles\Application\ResolveStepPrompt;
use App\Modules\Roles\Domain\PromptVersionMissing;
use App\Modules\Shared\Contracts\StepStartPayload;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\AgentService\AgentReadiness;
use App\Modules\Workflows\Domain\AgentService\AgentService;
use App\Modules\Workflows\Domain\AgentService\AgentServiceUnavailable;
use App\Modules\Workflows\Domain\AgentService\AgentStartNotAccepted;
use App\Modules\Workflows\Domain\AgentService\AgentStartRejected;
use App\Modules\Workflows\Domain\AgentService\AgentStartTombstoned;
use App\Modules\Workflows\Domain\AgentService\AgentTestMode;
use App\Modules\Workflows\Domain\AgentService\InterruptResult;
use App\Modules\Workflows\Domain\AgentService\StepStarted;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\IllegalTransition;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Domain\StepDefinition;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\InterruptAgentStep;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\StepSession;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * One dispatcher tick (docs/PROTOCOLS.md section 9, "Dispatcher"): honors the AI pause, promotes
 * steps whose inputs are done, retries ambiguous starts, then starts queued steps up to the
 * concurrency cap through the budget gate, a step-bound capability token, the context pack and the
 * agent service.
 *
 * A start has three outcomes besides success: not started (busy, throttled, refused connection:
 * back to queued, reservation released), ambiguous (timeout, other 5xx: the step stays "starting"
 * and is retried with the same idempotency key, up to MAX_START_ATTEMPTS, then interrupted and
 * failed), and refused (test mode: blocked; other 4xx: failed). A session id that arrives for a
 * step cancelled or paused meanwhile is stored, its token revoked and the session interrupted.
 *
 * Safe to run twice: one tick at a time (session advisory lock; a concurrent tick returns `busy`),
 * every start goes through EnforceStepBudget's atomic queued → running transition, and the agent
 * call carries the idempotency key of the step's current start (`step:{id}:start:{n}`).
 */
final readonly class StartReadySteps
{
    /** Arbitrary constant naming the dispatcher lock. */
    public const LOCK = 7_302_113_101;

    /** Start calls for one ambiguous start before the dispatcher gives up (one per tick). */
    public const MAX_START_ATTEMPTS = 5;

    public const TEST_MODE_SUMMARY = 'Test mode: the agent service has no Anthropic key, so no session can start';

    public function __construct(
        private DatabaseScope $scope,
        private RecordEvent $recordEvent,
        private EnforceStepBudget $budget,
        private BlockStep $block,
        private FailStep $fail,
        private QueueReadySteps $queueReady,
        private BuildContextPack $contextPacks,
        private IssueCapabilityToken $tokens,
        private WorkflowDefinitions $definitions,
        private AgentService $agent,
        private ResolveStepPrompt $prompts,
    ) {}

    /**
     * @return array{status: 'ok'|'busy'|'paused'|'agent_unreachable', queued: list<string>, started: list<string>, starting: list<string>, requeued: list<string>, blocked: list<string>, failed: list<string>}
     */
    public function handle(): array
    {
        $report = ['status' => 'ok', 'queued' => [], 'started' => [], 'starting' => [], 'requeued' => [], 'blocked' => [], 'failed' => []];
        if (! (bool) DB::selectOne('select pg_try_advisory_lock(?) as ok', [self::LOCK])->ok) {
            return ['status' => 'busy'] + $report;
        }
        try {
            return $this->tick($report);
        } finally {
            DB::select('select pg_advisory_unlock(?)', [self::LOCK]);
        }
    }

    /**
     * @param  array{status: 'ok', queued: list<string>, started: list<string>, starting: list<string>, requeued: list<string>, blocked: list<string>, failed: list<string>}  $report
     * @return array{status: 'ok'|'busy'|'paused'|'agent_unreachable', queued: list<string>, started: list<string>, starting: list<string>, requeued: list<string>, blocked: list<string>, failed: list<string>}
     */
    private function tick(array $report): array
    {
        if ($this->paused()) {
            return ['status' => 'paused'] + $report;
        }
        $report['queued'] = $this->queueReady->handle();

        [$starting, $candidates] = $this->scope->runAsOwner(fn (): array => [
            RunStep::query()->where('status', StepStatus::Running->value)->whereNull('session_id')->where('start_count', '>', 0)
                ->whereIn('run_id', fn ($q) => self::agentDriven($q->select('id')->from('workflow_runs')))
                ->orderBy('started_at')->pluck('id')->all(),
            RunStep::query()->where('status', StepStatus::Queued->value)
                ->whereIn('run_id', fn ($q) => self::agentDriven($q->select('id')->from('workflow_runs')->whereIn('status', RunStatus::dispatchable())))
                // A client the owner paused starts nothing (its steps wait in queued).
                ->where(fn ($q) => $q->whereNull('client_id')->orWhereNotIn('client_id', fn ($c) => $c->select('id')->from('clients')->whereNotNull('ai_paused_at')))
                // Consulted child steps first: their asker holds a slot and waits for them.
                ->orderByRaw('(consultation_id is null)')->orderBy('created_at')->orderBy('attempt')->orderBy('id')->limit(50)->pluck('id')->all(),
        ]);
        $candidates = $this->groupSiblings(array_values($candidates));
        if ($starting === [] && $candidates === []) {
            return $report;
        }

        $readiness = $this->agent->readiness();
        if ($readiness === AgentReadiness::Unreachable) {
            Log::warning('dispatcher: agent service unreachable; queued steps wait', ['queued' => count($candidates), 'starting' => count($starting)]);

            return ['status' => 'agent_unreachable'] + $report;
        }

        foreach ($starting as $stepId) {
            $outcome = $this->guard((string) $stepId, fn (): string => $this->retryStart((string) $stepId));
            if ($outcome !== 'skipped') {
                $report[$outcome][] = (string) $stepId;
            }
        }

        // Consulted child steps take no slot (their asker holds one and waits for them; bounded
        // to 3 per step), so a full cap of askers cannot deadlock on their own questions.
        $slots = (int) config('orbit.max_concurrent_steps') - $this->scope->runAsOwner(fn (): int => RunStep::query()->where('status', StepStatus::Running->value)->whereNull('consultation_id')->count());
        $consulting = $this->scope->runAsOwner(fn (): array => RunStep::query()->whereIn('id', $candidates)->whereNotNull('consultation_id')->pluck('id')->all());
        foreach ($candidates as $stepId) {
            $isConsultation = in_array($stepId, $consulting, true);
            if ($slots <= 0 && ! $isConsultation) {
                continue;
            }
            $outcome = $this->guard((string) $stepId, fn (): string => $this->startOne((string) $stepId, $readiness));
            if ($outcome === 'paused') {
                return ['status' => 'paused'] + $report;
            }
            if ($outcome !== 'skipped') {
                $report[$outcome][] = (string) $stepId;
            }
            if (! $isConsultation && in_array($outcome, ['started', 'starting'], true)) {
                $slots--;
            }
        }

        return $report;
    }

    /**
     * Steps of one `parallel_group` in one run are started together: the oldest member's place in
     * the queue is kept and its siblings follow it directly, so a group takes the free slots
     * before an unrelated step queued after its first member does (docs/WORKFLOWS.md).
     *
     * @param  list<mixed>  $candidates  queued step ids in start order
     * @return list<mixed>
     */
    private function groupSiblings(array $candidates): array
    {
        if (count($candidates) < 2) {
            return $candidates;
        }
        $groups = $this->scope->runAsOwner(fn (): array => RunStep::query()->whereIn('id', $candidates)->whereNotNull('parallel_group')
            ->get(['id', 'run_id', 'parallel_group'])->mapWithKeys(fn (RunStep $s): array => [(string) $s->id => $s->run_id.':'.$s->parallel_group])->all());
        if ($groups === []) {
            return $candidates;
        }
        $ordered = [];
        $placed = [];
        foreach ($candidates as $id) {
            if (isset($placed[(string) $id])) {
                continue;
            }
            $ordered[] = $id;
            $placed[(string) $id] = true;
            $group = $groups[(string) $id] ?? null;
            if ($group === null) {
                continue;
            }
            foreach ($candidates as $other) {
                if (! isset($placed[(string) $other]) && ($groups[(string) $other] ?? null) === $group) {
                    $ordered[] = $other;
                    $placed[(string) $other] = true;
                }
            }
        }

        return $ordered;
    }

    /**
     * One step's failure never stops the tick, and logs carry ids and the error class only (an
     * exception message can hold row content).
     *
     * @param  callable(): string  $work
     * @return 'started'|'starting'|'requeued'|'blocked'|'failed'|'paused'|'skipped'
     */
    private function guard(string $stepId, callable $work): string
    {
        try {
            /** @var 'started'|'starting'|'requeued'|'blocked'|'failed'|'paused'|'skipped' */
            return $work();
        } catch (Throwable $e) {
            Log::error('dispatcher: step start failed', $this->logContext($stepId) + ['error_class' => $e::class, 'code' => $e->getCode()]);

            return 'skipped';
        }
    }

    /**
     * Runs the agent service works on: not `testing_*` ones, which the local office test endpoint
     * drives (docs/API-CONTRACTS.md A.1). Applied to both the queued and the starting lists.
     */
    private static function agentDriven(QueryBuilder $runs): QueryBuilder
    {
        return $runs->whereRaw('left(definition_key, ?) <> ?', [strlen(WorkflowDefinition::TESTING_PREFIX), WorkflowDefinition::TESTING_PREFIX]);
    }

    /** @return 'started'|'starting'|'requeued'|'blocked'|'failed'|'paused'|'skipped' */
    private function startOne(string $stepId, AgentReadiness $readiness): string
    {
        $step = $this->scope->runAsOwner(fn (): ?RunStep => RunStep::query()->whereKey($stepId)->where('status', StepStatus::Queued->value)->first());
        if ($step === null) {
            return 'skipped';
        }
        $definition = $this->definitionFor($step);
        if ($definition === null) {
            $this->block->handle($step, 'policy', "Step {$step->key} has no loaded definition; blocked", ['error' => 'definition_missing']);

            return 'blocked';
        }
        if ($readiness === AgentReadiness::TestMode) {
            $this->block->handle($step, 'policy', self::TEST_MODE_SUMMARY, ['test_mode' => true, 'missing_credential' => 'ANTHROPIC_API_KEY']);

            return 'blocked';
        }
        // The step's recorded prompt version must still be stored (p1.roles_v0); versions are
        // immutable and never deleted, so this fails only on a broken database.
        try {
            $this->prompts->handle($step->role_key, $step->prompt_version, $definition->tokenScopes());
        } catch (PromptVersionMissing) {
            $this->block->handle($step, 'policy', "Step {$step->key} records a prompt version that is not stored; blocked", ['error' => 'prompt_version_missing', 'prompt_version' => $step->prompt_version]);

            return 'blocked';
        }
        // Environment-dependent limits are checked when a step starts (review M5).
        if ($definition->deadlineSeconds > WorkflowDefinitions::maxDeadlineSeconds()) {
            $this->block->handle($step, 'policy', "Step {$step->key} runs longer than a capability token lives; blocked", ['deadline_s' => $definition->deadlineSeconds, 'token_ttl_s' => WorkflowDefinitions::maxDeadlineSeconds()]);

            return 'blocked';
        }

        // The pause flag is read under a share lock in the transaction that starts the step, so a
        // pause committed meanwhile is either seen here or waits for this start to commit.
        try {
            $started = DB::transaction(fn (): ?bool => $this->scope->runAsOwner(function () use ($step, $definition): ?bool {
                if ($this->pausedLocked()) {
                    return null;
                }

                return $this->budget->startIfWithinBudget($step, $definition->maxBudgetUsd, $definition->imageBudgetUsd);
            }));
        } catch (IllegalTransition) {
            return 'skipped'; // no longer queued (cancelled meanwhile)
        } catch (LogicException $e) {
            Log::warning('dispatcher: start refused', $this->logContext($step) + ['error_class' => $e::class]);

            return 'skipped';
        }
        if ($started === null) {
            return 'paused';
        }
        if ($started === false) {
            return 'blocked';
        }

        try {
            $payload = $this->prepare($step->id, $definition, fresh: true);
        } catch (Throwable $e) {
            Log::error('dispatcher: could not prepare the step session', $this->logContext($step) + ['error_class' => $e::class, 'code' => $e->getCode()]);
            $this->fail->handle($step->id, 'dispatch_error', 'policy', "Step {$step->key} could not be prepared; blocked for owner decision", ['message' => 'Token or context pack could not be created.'], releaseReservation: true);
            $this->releaseIfNoSession($step->id);

            return 'failed';
        }
        if ($payload === null) {
            return 'skipped'; // cancelled or paused before the call: handled in prepare
        }

        return $this->send($step->id, $payload[0], $payload[1], firstCall: true);
    }

    /**
     * A starting step: retry the same start, or give up after MAX_START_ATTEMPTS.
     *
     * @return 'started'|'starting'|'requeued'|'blocked'|'failed'|'skipped'
     */
    private function retryStart(string $stepId): string
    {
        $step = $this->scope->runAsOwner(fn (): ?RunStep => RunStep::query()->find($stepId));
        if ($step === null || ! $step->isStarting()) {
            return 'skipped';
        }
        if ($step->start_attempts >= self::MAX_START_ATTEMPTS) {
            return $this->giveUp($step);
        }
        $definition = $this->definitionFor($step);
        if ($definition === null) {
            return 'skipped';
        }
        $payload = $this->prepare($step->id, $definition, fresh: false);
        if ($payload === null) {
            return 'skipped';
        }

        return $this->send($step->id, $payload[0], $payload[1], firstCall: false);
    }

    /**
     * Interrupt, then fail the step for the owner. The reservation is released only when the agent
     * service confirms it never recorded a start; otherwise the spend is unknown and stays reserved.
     *
     * @return 'failed'
     */
    private function giveUp(RunStep $step): string
    {
        try {
            // Under the tombstone contract a 404 proves this start never ran and never will.
            $result = $this->agent->interruptStep($step->id, $step->start_count, "step:{$step->id}:interrupt:{$step->start_count}");
        } catch (AgentServiceUnavailable) {
            $result = null;
        }
        $this->fail->handle(
            $step->id,
            'start_unconfirmed',
            'recovery',
            "Agent service never confirmed step {$step->key}; blocked for owner decision",
            ['start_attempts' => $step->start_attempts, 'interrupt' => $result->value ?? 'unreachable'],
            releaseReservation: $result === InterruptResult::NotFound,
        );

        return 'failed';
    }

    /**
     * Run to running, a step-bound token, the context pack; returns the start request and its key,
     * or null when the step is no longer running, its run is no longer dispatchable, or the AI was
     * paused (a fresh start goes back to queued: nothing was sent yet).
     *
     * @return array{0: StepStartPayload, 1: string}|null
     */
    private function prepare(string $stepId, StepDefinition $definition, bool $fresh): ?array
    {
        return DB::transaction(fn (): ?array => $this->scope->runAsOwner(function () use ($stepId, $definition, $fresh): ?array {
            $step = RunStep::query()->lockForUpdate()->findOrFail($stepId);
            $run = WorkflowRun::query()->lockForUpdate()->findOrFail($step->run_id);
            $runnable = $step->stepStatus() === StepStatus::Running
                && ($fresh || $step->isStarting())
                && in_array($run->status, RunStatus::dispatchable(), true);
            if (! $runnable) {
                self::releaseUnstarted($step);

                return null;
            }
            if ($this->pausedLocked()) {
                if ($fresh) {
                    self::requeue($step);
                }

                return null;
            }
            if ($run->runStatus() === RunStatus::Queued) {
                $run->transitionTo(RunStatus::Running, ['started_at' => CarbonImmutable::now()]);
            }
            // The role's prompt: the active version at the row's first start, the recorded one
            // after that (docs/API-CONTRACTS.md section C, role prompts).
            $prompt = $this->prompts->handle($step->role_key, $step->prompt_version, $definition->tokenScopes());
            if ($step->prompt_version === null && $prompt->label !== null) {
                $step->update(['prompt_version' => $prompt->label]);
            }
            $pack = $this->contextPacks->handle($step, $definition);
            // Every call gets its own token; tokens of an ambiguous start stay live until the step
            // ends, so a session that did start keeps working (docs/TOOL-PERMISSIONS.md).
            $token = $this->tokens->handle(
                clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
                roleKey: $step->role_key,
                scopes: $definition->tokenScopes(),
                runId: $step->run_id,
                stepId: $step->id,
                imageBudgetUsd: bcadd(Usd::of($step->image_budget_usd)->amount, '0', 4),
            );
            // Counted before the call, so a crash during the call still counts.
            $step->update(['context_pack_id' => $pack->id, 'start_attempts' => $step->start_attempts + 1]);

            return [new StepStartPayload(
                runId: $step->run_id,
                stepId: $step->id,
                roleKey: $step->role_key,
                model: $definition->model,
                effort: $definition->effort,
                promptVersion: $prompt->label,
                capabilityToken: $token,
                contextPackId: $pack->id,
                brief: $definition->brief.(Usd::of($step->image_budget_usd)->isZero() && ! $definition->imageBudgetUsd->isZero() ? ' '.OptionalImagery::NOTICE : ''),
                outputSchema: $definition->envelopeSchema(),
                maxTurns: $definition->maxTurns,
                maxBudgetUsd: (float) $definition->maxBudgetUsd->amount,
                imageBudgetUsd: (float) $step->image_budget_usd,
                deadlineSeconds: $definition->deadlineSeconds,
                agents: $prompt->agents,
                systemPrompt: $prompt->systemPrompt,
            ), $step->startKey()];
        }));
    }

    /** @return 'started'|'starting'|'requeued'|'blocked'|'failed'|'skipped' */
    private function send(string $stepId, StepStartPayload $payload, string $key, bool $firstCall): string
    {
        try {
            $session = $this->agent->startStep($payload, $key);
        } catch (AgentStartTombstoned) {
            // An interrupt (pause, cancel) reached the agent first: this start never ran.
            $this->transact($stepId, fn (RunStep $s) => $s->isStarting() ? self::requeue($s) : self::releaseUnstarted($s));

            return 'requeued';
        } catch (AgentStartNotAccepted) {
            // Conclusive only on the first call; a later refusal says nothing about an earlier
            // ambiguous call, so the step stays starting.
            if (! $firstCall) {
                return 'starting';
            }
            $this->transact($stepId, fn (RunStep $s) => $s->isStarting() ? self::requeue($s) : self::releaseUnstarted($s));

            return 'requeued';
        } catch (AgentServiceUnavailable) {
            Log::warning('dispatcher: agent service did not answer the start; will retry with the same key', $this->logContext($stepId));

            return 'starting';
        } catch (AgentTestMode|AgentStartRejected $e) {
            if (! $firstCall) {
                // A refusal of a retry says nothing about the earlier ambiguous call, which may have
                // started a session: fail for the owner, keep the reservation (re-review L4).
                $this->fail->handle($stepId, $e instanceof AgentTestMode ? 'test_mode' : 'agent_rejected', 'policy', 'Agent service refused a retried start; blocked for owner decision', $e instanceof AgentStartRejected ? ['status' => $e->status, 'code' => $e->errorCode] : $e->detail(), releaseReservation: false);
                // The earlier call's session, if any, must stop too (tokens are revoked by FailStep).
                $start = $this->scope->runAsOwner(fn (): int => RunStep::query()->findOrFail($stepId)->start_count);
                InterruptAgentStep::dispatch($stepId, $start);

                return 'failed';
            }
            if ($e instanceof AgentStartRejected) {
                $this->fail->handle($stepId, 'agent_rejected', 'policy', 'Agent service refused the step; blocked for owner decision', ['status' => $e->status, 'code' => $e->errorCode], releaseReservation: true);
                $this->releaseIfNoSession($stepId);

                return 'failed';
            }
            $this->transact($stepId, function (RunStep $s) use ($e): void {
                self::releaseUnstarted($s);
                if ($s->isStarting()) {
                    $this->block->handle($s, 'policy', $e->summary(), $e->detail());
                }
            });

            return 'blocked';
        }

        return $this->accept($stepId, $session);
    }

    /**
     * The agent opened a session. The id is always stored (even on a row cancelled meanwhile, so
     * the session's late report matches); a step still running and not paused records
     * `step.started`; otherwise the token is revoked and the session interrupted.
     *
     * @return 'started'|'blocked'|'skipped'
     */
    private function accept(string $stepId, StepStarted $session): string
    {
        [$outcome, $interrupt, $start] = DB::transaction(fn (): array => $this->scope->runAsOwner(function () use ($stepId, $session): array {
            $step = RunStep::query()->lockForUpdate()->findOrFail($stepId);
            if ($step->session_id === null) {
                $step->update(['session_id' => $session->sessionId]);
                StepSession::remember($step, $session->sessionId);
            } elseif (! hash_equals($step->session_id, $session->sessionId)) {
                Log::error('dispatcher: agent returned a different session for the same start', $this->logContext($step));

                return ['skipped', true, $step->start_count];
            }
            if ($step->stepStatus() !== StepStatus::Running) {
                if ($step->stepStatus() !== StepStatus::Completed) {
                    self::revokeTokens($step->id);

                    return ['skipped', true, $step->start_count];
                }

                return ['skipped', false, $step->start_count]; // the completion arrived first and adopted the session
            }
            if ($this->pausedLocked()) {
                self::revokeTokens($step->id);
                $this->block->handle($step, 'paused', "Step {$step->key} paused before it started", ['reason' => 'ai_paused']);

                return ['blocked', true, $step->start_count];
            }
            $this->recordEvent->handle(self::startedEvent($step, $session->model));
            if (($review = ReviewEvents::requested($step)) !== null) {
                $this->recordEvent->handle($review);
            }

            return ['started', false, $step->start_count];
        }));
        if ($interrupt) {
            InterruptAgentStep::dispatch($stepId, $start);
        }

        return $outcome;
    }

    /** `step.started` for the step's current start; recorded once (accept or an early completion). */
    public static function startedEvent(RunStep $step, ?string $model): EventData
    {
        return new EventData(
            type: EventType::StepStarted,
            actor: 'system',
            summary: "Step {$step->key} started for {$step->role_key}",
            source: EventSource::Laravel,
            // Never the session id (review D2): it binds stream entries to the step.
            payload: ['model' => $model, 'attempt' => $step->attempt, 'start' => $step->start_count],
            runId: $step->run_id,
            stepId: $step->id,
            roleKey: $step->role_key,
            clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
            id: EventIds::for($step->startKey(), 'started'),
        );
    }

    /** A starting step whose start did not happen goes back to queued: nothing spent, nothing recorded. */
    private static function requeue(RunStep $step): void
    {
        self::releaseUnstarted($step);
        $step->transitionTo(StepStatus::Queued, ['start_attempts' => 0, 'started_at' => null]);
    }

    /** A step with no session spent nothing: release its reservation and revoke its tokens. */
    private static function releaseUnstarted(RunStep $step): void
    {
        if ($step->session_id !== null) {
            return;
        }
        if ($step->max_budget_usd !== null && $step->reservation_released_at === null) {
            $step->update(['reservation_released_at' => CarbonImmutable::now()]);
        }
        app(ExecutionReservations::class)->releaseUnstarted($step);
        self::revokeTokens($step->id);
    }

    private function releaseIfNoSession(string $stepId): void
    {
        $this->transact($stepId, fn (RunStep $s) => self::releaseUnstarted($s));
    }

    /** @param callable(RunStep): mixed $work */
    private function transact(string $stepId, callable $work): void
    {
        DB::transaction(fn () => $this->scope->runAsOwner(function () use ($stepId, $work): void {
            $work(RunStep::query()->lockForUpdate()->findOrFail($stepId));
        }));
    }

    private static function revokeTokens(string $stepId): void
    {
        DB::update('update capability_tokens set revoked_at = ? where step_id = ? and revoked_at is null', [CarbonImmutable::now()->utc()->format('Y-m-d H:i:s.u\Z'), $stepId]);
    }

    private function definitionFor(RunStep $step): ?StepDefinition
    {
        try {
            return $this->scope->runAsOwner(fn (): StepDefinition => $this->definitions->stepFor($step));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function paused(): bool
    {
        $flag = SystemFlag::query()->find('ai_paused');

        return (bool) ($flag?->value['paused'] ?? false);
    }

    /** The flag under a share lock; must run inside the caller's transaction. */
    private function pausedLocked(): bool
    {
        SystemFlag::query()->insertOrIgnore(['key' => 'ai_paused', 'value' => json_encode(['paused' => false]), 'created_at' => now(), 'updated_at' => now()]);
        $flag = SystemFlag::query()->whereKey('ai_paused')->sharedLock()->first();

        return (bool) ($flag?->value['paused'] ?? false);
    }

    /** @return array<string, string|null> */
    private function logContext(RunStep|string $step): array
    {
        if (is_string($step)) {
            $step = $this->scope->runAsOwner(fn (): ?RunStep => RunStep::query()->find($step)) ?? $step;
        }

        return is_string($step)
            ? ['step_id' => $step, 'run_id' => null, 'client_id' => null]
            : ['step_id' => $step->id, 'run_id' => $step->run_id, 'client_id' => $step->client_id];
    }
}
