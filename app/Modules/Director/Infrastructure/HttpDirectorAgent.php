<?php

declare(strict_types=1);

namespace App\Modules\Director\Infrastructure;

use App\Modules\Director\Domain\DirectorAgent;
use App\Modules\Director\Domain\DirectorTurnAccepted;
use App\Modules\Shared\Contracts\DirectorTurnStartPayload;
use App\Modules\Workflows\Domain\AgentService\AgentServiceUnavailable;
use App\Modules\Workflows\Domain\AgentService\AgentStartNotAccepted;
use App\Modules\Workflows\Domain\AgentService\AgentStartRejected;
use App\Modules\Workflows\Domain\AgentService\AgentTestMode;
use App\Modules\Workflows\Domain\AgentService\InterruptResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * The agent service's Director endpoints over HTTP (docs/API-CONTRACTS.md section C), with the
 * shared service token. Neither token nor the user's text is ever logged.
 */
final readonly class HttpDirectorAgent implements DirectorAgent
{
    public function __construct(private string $baseUrl, private string $serviceToken, private int $timeoutSeconds) {}

    public function startTurn(DirectorTurnStartPayload $payload, string $idempotencyKey): DirectorTurnAccepted
    {
        try {
            $response = $this->request()->withHeaders(['Idempotency-Key' => $idempotencyKey, 'X-Orbit-Execution-Mode' => (string) config('orbit.execution_mode')])->post('/director/turns', $payload->toArray());
        } catch (ConnectionException $e) {
            if (preg_match('/^cURL error (6|7):/', $e->getMessage()) === 1) {
                throw new AgentStartNotAccepted('Agent service refused the connection.', previous: $e);
            }
            throw new AgentServiceUnavailable('Agent service did not answer the Director turn.', previous: $e);
        }
        $code = $response->json('error.code');
        $code = is_string($code) ? $code : 'unknown';
        if (($response->status() === 503 && $code === 'busy') || in_array($response->status(), [408, 429], true) || ($response->status() === 409 && $code === 'session_busy')) {
            throw new AgentStartNotAccepted("Agent service did not take the Director turn ({$response->status()} {$code}).");
        }
        if ($code === 'dependency_missing') {
            $dependency = $response->json('error.dependency');
            throw new AgentTestMode('Agent service is missing a dependency.', AgentTestMode::DEPENDENCY_MISSING, is_string($dependency) ? mb_substr($dependency, 0, 64) : null);
        }
        if ($response->serverError()) {
            throw new AgentServiceUnavailable("Agent service answered {$response->status()}.");
        }
        if ($response->status() === 409 && $code === 'test_mode') {
            throw AgentTestMode::fromAnswer($response->json('error.reason'));
        }
        if ($response->clientError()) {
            throw new AgentStartRejected($response->status(), $code);
        }
        $session = $response->json('data.session_id');
        $model = $response->json('data.model');
        if ($response->json('ok') !== true || ! is_string($session)) {
            throw new AgentServiceUnavailable('Agent service Director answer did not match the contract.');
        }
        try {
            return new DirectorTurnAccepted($session, is_string($model) ? $model : null);
        } catch (InvalidArgumentException) {
            throw new AgentServiceUnavailable('Agent service returned an invalid Director session id.');
        }
    }

    public function interruptTurn(string $userId, string $turnId, string $idempotencyKey): InterruptResult
    {
        try {
            $response = $this->request()->withHeaders(['Idempotency-Key' => $idempotencyKey])->post('/director/interrupt', ['user_id' => $userId, 'turn_id' => $turnId]);
        } catch (ConnectionException $e) {
            throw new AgentServiceUnavailable('Agent service unreachable.', previous: $e);
        }
        if ($response->status() === 404) {
            return InterruptResult::NotFound;
        }
        if (! $response->successful()) {
            throw new AgentServiceUnavailable("Agent service answered {$response->status()} to the Director interrupt.");
        }

        return InterruptResult::Aborted;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withToken($this->serviceToken)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(2)
            ->timeout($this->timeoutSeconds);
    }
}
