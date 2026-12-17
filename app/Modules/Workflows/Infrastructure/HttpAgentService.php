<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The agent service over HTTP (docs/API-CONTRACTS.md section C), with the shared service token.
 * The token and the capability token in the body are never logged.
 */
final readonly class HttpAgentService implements AgentService
{
    public function __construct(private string $baseUrl, private string $serviceToken, private int $timeoutSeconds) {}

    public function readiness(): AgentReadiness
    {
        try {
            $response = $this->request(3)->get('/health');
        } catch (Throwable $e) {
            Log::warning('agent service health unreachable', ['error' => $e::class]);

            return AgentReadiness::Unreachable;
        }
        if (! $response->successful()) {
            Log::warning('agent service health failed', ['status' => $response->status()]);

            return AgentReadiness::Unreachable;
        }

        if (config('orbit.execution_mode') === 'subscription_only'
            && ($response->json('execution.mode') !== 'subscription_only'
                || $response->json('execution.authentication') !== 'native_subscription'
                || $response->json('execution.ready') !== true)) {
            return AgentReadiness::TestMode;
        }

        // Only an explicit `true` means live; anything else is test mode (rule 8).
        return $response->json('credentials.anthropic') === true ? AgentReadiness::Live : AgentReadiness::TestMode;
    }

    public function startStep(StepStartPayload $payload, string $idempotencyKey): StepStarted
    {
        try {
            $response = $this->request($this->timeoutSeconds)->withHeaders(['Idempotency-Key' => $idempotencyKey, 'X-Orbit-Execution-Mode' => (string) config('orbit.execution_mode')])->post('/steps/start', $payload->toArray());
        } catch (ConnectionException $e) {
            // The request never left (host unresolvable, connection refused): nothing started.
            // Anything later (timeout, reset, empty reply) may have reached the service.
            if (self::neverConnected($e)) {
                throw new AgentStartNotAccepted('Agent service refused the connection.', previous: $e);
            }
            throw new AgentServiceUnavailable('Agent service did not answer the start.', previous: $e);
        }
        $code = $response->json('error.code');
        $code = is_string($code) ? $code : 'unknown';
        if (($response->status() === 503 && $code === 'busy') || in_array($response->status(), [408, 429], true)) {
            throw new AgentStartNotAccepted("Agent service did not take the start ({$response->status()}).");
        }
        // A missing dependency (session store, credentials file): nothing started, whatever the
        // status; the step is blocked in labelled test mode with the reason.
        if ($code === 'dependency_missing') {
            $dependency = $response->json('error.dependency');
            throw new AgentTestMode('Agent service is missing a dependency.', AgentTestMode::DEPENDENCY_MISSING, is_string($dependency) ? mb_substr($dependency, 0, 64) : null);
        }
        if ($response->serverError()) {
            throw new AgentServiceUnavailable("Agent service answered {$response->status()}.");
        }
        if ($response->status() === 409 && $code === 'not_started') {
            throw new AgentStartTombstoned('Agent service refused a tombstoned start.');
        }
        if ($response->status() === 409 && $code === 'test_mode') {
            throw AgentTestMode::fromAnswer($response->json('error.reason'));
        }
        if ($response->clientError()) {
            throw new AgentStartRejected($response->status(), $code);
        }

        return self::started($response);
    }

    public function interruptStep(string $stepId, int $startCount, string $idempotencyKey): InterruptResult
    {
        try {
            $response = $this->request($this->timeoutSeconds)->withHeaders(['Idempotency-Key' => $idempotencyKey])->post("/steps/{$stepId}/interrupt", ['start_count' => $startCount]);
        } catch (ConnectionException $e) {
            throw new AgentServiceUnavailable('Agent service unreachable.', previous: $e);
        }
        // 404: that start was never recorded and is now tombstoned, so it never ran and never will.
        if ($response->status() === 404) {
            return InterruptResult::NotFound;
        }
        if (! $response->successful()) {
            throw new AgentServiceUnavailable("Agent service answered {$response->status()} to the interrupt.");
        }

        return InterruptResult::Aborted;
    }

    /** cURL 6 (host not resolved) and 7 (could not connect): the request was never sent. */
    private static function neverConnected(ConnectionException $e): bool
    {
        return preg_match('/^cURL error (6|7):/', $e->getMessage()) === 1;
    }

    private function request(int $timeout): PendingRequest
    {
        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withToken($this->serviceToken)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(2)
            ->timeout($timeout);
    }

    private static function started(Response $response): StepStarted
    {
        $session = $response->json('data.session_id');
        $model = $response->json('data.model');
        if ($response->json('ok') !== true || ! is_string($session) || preg_match(StepStarted::SESSION_PATTERN, $session) !== 1) {
            // A 2xx we cannot read: the session may exist, so treat it like no answer.
            throw new AgentServiceUnavailable('Agent service start answer did not match the contract.');
        }

        return new StepStarted($session, is_string($model) ? $model : null);
    }
}
