<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Policy\Application\ExecutionReservations;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\AgentService\AgentService;
use App\Modules\Workflows\Domain\AgentService\InterruptResult;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the agent service to abort a step's session (`POST /steps/{id}/interrupt`, key
 * `step:{id}:interrupt`) after a cancel or a pause. Safe to run twice. If it never gets through,
 * the session still stops: its next heartbeat answers 409 and its token is revoked.
 *
 * A step that never got a session id holds a reservation whose spend is unknown; when the agent
 * answers 404 (that start is tombstoned: it never ran and never will), the reservation of that
 * start is released (review M8, re-review M2).
 */
final class InterruptAgentStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [2, 10, 30];

    public function __construct(public readonly string $stepId, public readonly int $startCount) {}

    public function handle(AgentService $agent, DatabaseScope $scope): void
    {
        $result = $agent->interruptStep($this->stepId, $this->startCount, "step:{$this->stepId}:interrupt:{$this->startCount}");
        if ($result !== InterruptResult::NotFound) {
            return;
        }
        // A 404 is durable proof that this exact execution never started, even if
        // the step row has since moved to another start. Never release its replacement.
        app(ExecutionReservations::class)->releaseTombstoned($this->stepId, $this->startCount);
        // Only the reservation of the start that was tombstoned, and only while no session of it
        // was ever stored (re-review M2).
        $scope->runAsOwner(fn () => DB::update(
            "update run_steps set reservation_released_at = ? where id = ? and start_count = ? and session_id is null and max_budget_usd is not null and reservation_released_at is null and status <> 'running'",
            [CarbonImmutable::now()->utc()->format('Y-m-d H:i:s.u\Z'), $this->stepId, $this->startCount],
        ));
    }

    /** The step is already cancelled, so there is nothing to block; the heartbeat 409 stops the session. */
    public function failed(Throwable $e): void
    {
        Log::warning('agent interrupt not delivered; the session stops at its next heartbeat', ['step_id' => $this->stepId, 'error_class' => $e::class]);
    }
}
