<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain\AgentService;

use App\Modules\Shared\Contracts\StepStartPayload;

/**
 * Laravel's port to the agent service (docs/API-CONTRACTS.md section C). The HTTP adapter is
 * HttpAgentService; tests bind a fake. Every call carries an idempotency key, so the dispatcher
 * and the interrupt job are safe to run twice.
 */
interface AgentService
{
    /** Never throws: an unreachable service is a readiness state. */
    public function readiness(): AgentReadiness;

    /**
     * @throws AgentStartNotAccepted 503 busy, 429, 408 or a refused connection: not started
     * @throws AgentServiceUnavailable timeout, another 5xx or an unreadable answer: the session
     *                                 may or may not exist, so nothing is assumed
     * @throws AgentStartTombstoned 409 not_started: an interrupt tombstoned this start
     * @throws AgentTestMode the service has no Anthropic key and started nothing
     * @throws AgentStartRejected any other refusal (4xx): nothing was started
     */
    public function startStep(StepStartPayload $payload, string $idempotencyKey): StepStarted;

    /**
     * Interrupts one start of a step. NotFound means the service tombstoned that start: it never
     * ran and any later call for it is refused (docs/API-CONTRACTS.md section C).
     *
     * @throws AgentServiceUnavailable
     */
    public function interruptStep(string $stepId, int $startCount, string $idempotencyKey): InterruptResult;
}
