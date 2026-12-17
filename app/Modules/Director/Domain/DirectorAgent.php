<?php

declare(strict_types=1);

namespace App\Modules\Director\Domain;

use App\Modules\Shared\Contracts\DirectorTurnStartPayload;
use App\Modules\Workflows\Domain\AgentService\AgentServiceUnavailable;
use App\Modules\Workflows\Domain\AgentService\AgentStartNotAccepted;
use App\Modules\Workflows\Domain\AgentService\AgentStartRejected;
use App\Modules\Workflows\Domain\AgentService\AgentTestMode;
use App\Modules\Workflows\Domain\AgentService\InterruptResult;

/**
 * Laravel's port to the agent service's Director endpoints (docs/API-CONTRACTS.md section C). The
 * HTTP adapter is HttpDirectorAgent; tests bind a fake. Every call carries an idempotency key.
 * Readiness is the shared AgentService::readiness check.
 */
interface DirectorAgent
{
    /**
     * @throws AgentTestMode 409 test_mode: no Anthropic key, nothing started
     * @throws AgentStartNotAccepted 503 busy, 429, 408, refused connection, 409 session_busy: nothing started
     * @throws AgentServiceUnavailable timeout, another 5xx or an unreadable answer: unknown
     * @throws AgentStartRejected any other 4xx: nothing started
     */
    public function startTurn(DirectorTurnStartPayload $payload, string $idempotencyKey): DirectorTurnAccepted;

    /** @throws AgentServiceUnavailable */
    public function interruptTurn(string $userId, string $turnId, string $idempotencyKey): InterruptResult;
}
