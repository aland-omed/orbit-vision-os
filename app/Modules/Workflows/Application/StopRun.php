<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Workflows\Domain\RunNotStoppable;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\Cache;

/**
 * `POST /api/v1/runs/{id}/stop`: the owner stops a run through CancelRun. The run is looked up
 * under the caller's own database scope, so row-level security decides whether it exists for them;
 * only then does CancelRun (an owner-scope action) touch it. Idempotent: CancelRun leaves a
 * cancelled run as it is, and a key is bound to the first run it stopped for a day.
 */
final readonly class StopRun
{
    private const KEY_TTL_SECONDS = 86_400;

    public function __construct(private CancelRun $cancel) {}

    /**
     * @param  array<string, mixed>  $attribution  extra `run.cancelled` payload, `via: director` for the Director's tool (ADR 0013)
     * @return array{run_id: string, status: string, changed: bool}
     *
     * @throws RunNotStoppable
     * @throws IdempotencyConflict
     */
    public function handle(string $runId, User $user, string $idempotencyKey, array $attribution = []): array
    {
        $slot = "run-stop:{$user->id}:".hash('sha256', $idempotencyKey);
        $bound = Cache::get($slot);
        if (is_string($bound) && $bound !== $runId) {
            throw new IdempotencyConflict('This idempotency key was used to stop a different run.');
        }
        // Visible under the caller's scope (RLS and the client scope), or not found.
        $run = WorkflowRun::query()->find($runId);
        if (! $run instanceof WorkflowRun) {
            throw new RunNotStoppable('not_found', 404, 'Not found.');
        }
        if ($run->runStatus() === RunStatus::Completed) {
            throw new RunNotStoppable('run_terminal', 409, 'This run has already completed.');
        }
        Cache::put($slot, $runId, self::KEY_TTL_SECONDS);
        $reason = ($attribution['via'] ?? null) === 'director' ? 'stopped by the owner via the Director' : 'stopped by the owner';
        $changed = $this->cancel->handle($run->id, "user:{$user->id}", $user->id, $reason, $attribution);

        return ['run_id' => $run->id, 'status' => RunStatus::Cancelled->value, 'changed' => $changed];
    }
}
