<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Director\Domain\DirectorAgent;
use App\Modules\Director\Domain\DirectorTurnAccepted;
use App\Modules\Shared\Contracts\DirectorTurnStartPayload;
use App\Modules\Workflows\Domain\AgentService\AgentServiceUnavailable;
use App\Modules\Workflows\Domain\AgentService\AgentStartNotAccepted;
use App\Modules\Workflows\Domain\AgentService\AgentStartRejected;
use App\Modules\Workflows\Domain\AgentService\AgentTestMode;
use App\Modules\Workflows\Domain\AgentService\InterruptResult;

/**
 * Stands in for the agent service's Director endpoints (docs/API-CONTRACTS.md section C): the same
 * key returns the same session; a user keeps one session id across turns (resume, never fork).
 */
final class FakeDirectorAgent implements DirectorAgent
{
    /** @var 'ok'|'test_mode'|'busy'|'rejected'|'unavailable' */
    public string $onStart = 'ok';

    /** @var list<array{payload: DirectorTurnStartPayload, key: string}> */
    public array $starts = [];

    /** @var list<array{user_id: string, turn_id: string, key: string}> */
    public array $interrupts = [];

    public function startTurn(DirectorTurnStartPayload $payload, string $idempotencyKey): DirectorTurnAccepted
    {
        $this->starts[] = ['payload' => $payload, 'key' => $idempotencyKey];
        match ($this->onStart) {
            'test_mode' => throw new AgentTestMode('fake: no key'),
            'busy' => throw new AgentStartNotAccepted('fake: busy'),
            'rejected' => throw new AgentStartRejected(422, 'invalid_input'),
            'unavailable' => throw new AgentServiceUnavailable('fake: no answer'),
            'ok' => null,
        };

        return new DirectorTurnAccepted($payload->sessionId ?? 'director-session-'.substr(hash('sha256', $payload->userId), 0, 12), 'claude-opus-5-5');
    }

    public function interruptTurn(string $userId, string $turnId, string $idempotencyKey): InterruptResult
    {
        $this->interrupts[] = ['user_id' => $userId, 'turn_id' => $turnId, 'key' => $idempotencyKey];

        return InterruptResult::Aborted;
    }
}
