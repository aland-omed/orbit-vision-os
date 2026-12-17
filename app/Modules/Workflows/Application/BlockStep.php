<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Stops a step with a reason the owner can resolve: the step becomes `blocked`, a `blockers` row
 * records why, the run becomes `blocked` too (it waits for the owner; its other ready steps still
 * start), and `step.blocked` is recorded (last, per the event ordering rule). Idempotent: a
 * step that already has an open blocker for the same reason is left as it is.
 */
final readonly class BlockStep
{
    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent) {}

    /**
     * @param  array<string, mixed>  $detail  stored on the blocker
     * @param  array<string, mixed>|null  $eventDetail  what `step.blocked` carries instead, when the
     *                                                  detail holds text that must not reach events (M4)
     */
    public function handle(RunStep $step, string $reasonCode, string $summary, array $detail = [], ?array $eventDetail = null): Blocker
    {
        return DB::transaction(fn (): Blocker => $this->scope->runAsOwner(function () use ($step, $reasonCode, $summary, $detail, $eventDetail): Blocker {
            $locked = RunStep::query()->lockForUpdate()->findOrFail($step->id);
            if (in_array($locked->status, ['completed', 'failed', 'cancelled'], true)) {
                throw new LogicException("A {$locked->status} step cannot be blocked.");
            }
            $open = Blocker::query()->where('step_id', $locked->id)->where('reason_code', $reasonCode)->whereNull('resolved_at')->first();
            if ($open !== null) {
                // Same reason, still unresolved: keep one blocker and one event, but the step's
                // persisted state must say blocked (a re-queued step that still does not fit).
                if ($locked->status !== 'blocked') {
                    $locked->update(['status' => 'blocked']);
                }
                self::blockRun($locked->run_id);

                return $open;
            }

            $locked->update(['status' => 'blocked']);
            self::blockRun($locked->run_id);
            $blocker = Blocker::query()->create([
                'step_id' => $locked->id,
                'run_id' => $locked->run_id,
                'client_id' => $locked->client_id,
                'reason_code' => $reasonCode,
                'detail' => $detail,
            ]);
            $this->recordEvent->handle(new EventData(
                type: EventType::StepBlocked,
                actor: 'system',
                summary: mb_substr($summary, 0, 200),
                source: EventSource::Laravel,
                payload: ['reason_code' => $reasonCode, 'blocker_id' => $blocker->id] + ($eventDetail ?? $detail),
                runId: $locked->run_id,
                stepId: $locked->id,
                roleKey: $locked->role_key,
                clientId: $locked->client_id === null ? null : ClientId::fromString($locked->client_id),
            ));

            return $blocker;
        }));
    }

    /** Step lock first, then the run (the order RecordCost and CompleteStep use too). */
    public static function blockRun(string $runId): void
    {
        $run = WorkflowRun::query()->lockForUpdate()->findOrFail($runId);
        if (in_array($run->runStatus(), [RunStatus::Queued, RunStatus::Running], true)) {
            $run->transitionTo(RunStatus::Blocked);
        }
    }
}
