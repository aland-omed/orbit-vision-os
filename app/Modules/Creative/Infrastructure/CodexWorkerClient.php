<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Laravel to Codex worker calls (docs/API-CONTRACTS.md E.1). The worker is a separate process with the Codex key. */
final class CodexWorkerClient
{
    /**
     * @param  array<string, mixed>  $body  the CodexTaskRequest
     * @return array{status: int, body: array<string, mixed>|null, unreachable: bool}
     */
    public function start(string $taskId, array $body): array
    {
        try {
            $r = $this->request((int) config('orbit.codex.timeout_seconds'))
                ->withHeaders(['Idempotency-Key' => "codex:{$taskId}", 'X-Orbit-Execution-Mode' => (string) config('orbit.execution_mode')])
                ->post('/codex/tasks', $body);
        } catch (ConnectionException) {
            return ['status' => 0, 'body' => null, 'unreachable' => true];
        }
        $json = $r->json();

        return ['status' => $r->status(), 'body' => is_array($json) ? $json : null, 'unreachable' => false];
    }

    /** @return array{state: string, reason: string|null, model: string|null} state live|test_mode|unreachable */
    public function readiness(): array
    {
        try {
            $r = $this->request(3)->get('/health');
        } catch (ConnectionException) {
            return ['state' => 'unreachable', 'reason' => 'worker_unreachable', 'model' => null];
        }
        $codex = $r->json('codex');
        if (! $r->ok() || ! is_array($codex)) {
            return ['state' => 'unreachable', 'reason' => 'worker_unreachable', 'model' => null];
        }

        return [
            'state' => ($codex['ready'] ?? false) === true ? 'live' : 'test_mode',
            'reason' => is_string($codex['reason'] ?? null) ? $codex['reason'] : null,
            'model' => is_string($codex['model'] ?? null) ? $codex['model'] : null,
        ];
    }

    private function request(int $timeout): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('orbit.codex.worker_url'), '/'))
            ->withToken((string) config('orbit.service_token'))
            ->acceptJson()
            ->timeout($timeout);
    }
}
