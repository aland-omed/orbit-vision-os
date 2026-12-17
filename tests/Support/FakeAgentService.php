<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Shared\Contracts\StepStartPayload;
use App\Modules\Workflows\Domain\AgentService\AgentReadiness;
use App\Modules\Workflows\Domain\AgentService\AgentService;
use App\Modules\Workflows\Domain\AgentService\AgentServiceUnavailable;
use App\Modules\Workflows\Domain\AgentService\AgentStartNotAccepted;
use App\Modules\Workflows\Domain\AgentService\AgentStartRejected;
use App\Modules\Workflows\Domain\AgentService\AgentStartTombstoned;
use App\Modules\Workflows\Domain\AgentService\AgentTestMode;
use App\Modules\Workflows\Domain\AgentService\InterruptResult;
use App\Modules\Workflows\Domain\AgentService\StepStarted;
use Closure;
use RuntimeException;

/**
 * Stands in for the agent service in tests and behaves like the contract in docs/API-CONTRACTS.md
 * section C: the same idempotency key returns the same session, a key it never started is started
 * on a repeat, and an interrupt for a start it never recorded answers 404 and tombstones that start,
 * so a later start call for it is refused with `not_started` (AgentStartTombstoned).
 *
 * Start outcomes, per call from `$script` (first entry first) or else `$onStart`:
 * - `ok`: a session starts and its id is returned;
 * - `lost_answer`: a session starts but the answer is lost (AgentServiceUnavailable);
 * - `unavailable`: no answer and nothing started (also AgentServiceUnavailable: Laravel cannot tell);
 * - `busy`: 503 busy, nothing started (AgentStartNotAccepted);
 * - `test_mode`, `rejected`: 409 test_mode, 422.
 *
 * `$beforeStart` runs when the call arrives, before anything starts: it models an interrupt that
 * overtakes a start still in flight. `$duringStart` runs inside the call, after a session started
 * and before the answer returns: it models a cancel issued from inside startStep, or a completion
 * that arrives before accept.
 */
final class FakeAgentService implements AgentService
{
    public AgentReadiness $readiness = AgentReadiness::Live;

    /** @var 'ok'|'lost_answer'|'unavailable'|'busy'|'test_mode'|'dependency_missing'|'rejected' */
    public string $onStart = 'ok';

    /** @var list<'ok'|'lost_answer'|'unavailable'|'busy'|'test_mode'|'dependency_missing'|'rejected'> */
    public array $script = [];

    /** @var (Closure(StepStartPayload, string): void)|null called with the payload and the new session id */
    public ?Closure $duringStart = null;

    /** @var (Closure(StepStartPayload): void)|null */
    public ?Closure $beforeStart = null;

    /** Runs before readiness answers (to change the world mid-tick). */
    public ?Closure $onReadiness = null;

    public bool $interruptUnreachable = false;

    /** @var list<array{payload: StepStartPayload, key: string}> */
    public array $starts = [];

    /** @var list<array{step_id: string, key: string}> */
    public array $interrupts = [];

    /** @var array<string, string> idempotency key => session id */
    private array $sessions = [];

    /** @var array<string, true> start keys `step:{id}:start:{n}` that were tombstoned */
    private array $tombstones = [];

    public function readiness(): AgentReadiness
    {
        if ($this->onReadiness !== null) {
            ($this->onReadiness)();
        }

        return $this->readiness;
    }

    public function startStep(StepStartPayload $payload, string $idempotencyKey): StepStarted
    {
        $this->starts[] = ['payload' => $payload, 'key' => $idempotencyKey];
        if ($this->beforeStart !== null) {
            ($this->beforeStart)($payload);
        }
        if (isset($this->tombstones[$idempotencyKey])) {
            throw new AgentStartTombstoned('fake: 409 not_started');
        }
        $mode = array_shift($this->script) ?? $this->onStart;

        // An earlier call with this key already started the session: return it (contract C).
        if (isset($this->sessions[$idempotencyKey]) && in_array($mode, ['ok', 'lost_answer'], true)) {
            $mode = 'ok';
        }

        match ($mode) {
            'unavailable' => throw new AgentServiceUnavailable('fake: no answer'),
            'busy' => throw new AgentStartNotAccepted('fake: 503 busy'),
            'test_mode' => throw new AgentTestMode('fake: no ANTHROPIC_API_KEY'),
            'dependency_missing' => throw new AgentTestMode('fake: no session store', AgentTestMode::DEPENDENCY_MISSING, 'session_store'),
            'rejected' => throw new AgentStartRejected(422, 'invalid_input'),
            'ok', 'lost_answer' => null,
        };

        $fresh = ! isset($this->sessions[$idempotencyKey]);
        $session = $this->sessions[$idempotencyKey] ??= 'fake-session-'.substr(hash('sha256', $idempotencyKey), 0, 16);
        if ($fresh && $this->duringStart !== null) {
            ($this->duringStart)($payload, $session);
        }
        if ($mode === 'lost_answer') {
            throw new AgentServiceUnavailable('fake: session started, answer lost');
        }

        return new StepStarted($session, $payload->model);
    }

    public function interruptStep(string $stepId, int $startCount, string $idempotencyKey): InterruptResult
    {
        $this->interrupts[] = ['step_id' => $stepId, 'key' => $idempotencyKey];
        if ($this->interruptUnreachable) {
            throw new AgentServiceUnavailable('fake: interrupt not delivered');
        }
        $startKey = "step:{$stepId}:start:{$startCount}";
        if (isset($this->sessions[$startKey])) {
            return InterruptResult::Aborted;
        }
        $this->tombstones[$startKey] = true;

        return InterruptResult::NotFound;
    }

    /** The session the fake opened for a start key, if any. */
    public function sessionFor(string $idempotencyKey): ?string
    {
        return $this->sessions[$idempotencyKey] ?? null;
    }

    /** The last start request the dispatcher sent for a step. */
    public function startFor(string $stepId): StepStartPayload
    {
        foreach (array_reverse($this->starts) as $start) {
            if ($start['payload']->stepId === $stepId) {
                return $start['payload'];
            }
        }
        throw new RuntimeException("No start for step {$stepId}.");
    }
}
