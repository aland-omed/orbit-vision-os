<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Promotes `pending` steps whose dependencies are all `completed`, none of them owing an approval
 * (`awaiting_approval_kind`, review D3; p1.approval clears it), to `queued` and records
 * `step.queued`, in runs the dispatcher works on (not awaiting approval, not finished). Each step
 * is promoted in its own short transaction under `FOR UPDATE SKIP LOCKED`; safe to run twice.
 */
final readonly class QueueReadySteps
{
    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent) {}

    /** @return list<string> ids of the steps queued */
    public function handle(): array
    {
        $ready = $this->scope->runAsOwner(fn (): array => self::ready()
            ->orderBy('created_at')
            ->orderBy('id') // UUID v7: creation order within the same second
            ->limit(100)
            ->pluck('id')
            ->all());

        $queued = [];
        foreach ($ready as $id) {
            if ($this->queueIfReady((string) $id)) {
                $queued[] = (string) $id;
            }
        }

        return $queued;
    }

    /**
     * Promotes one step under the same rule, re-checked under the step's lock: `pending`, every
     * dependency `completed` with no approval owed, run dispatchable. False when it is not ready or
     * another writer holds it. Used by the tick above and by the local office test endpoint.
     */
    public function queueIfReady(string $stepId): bool
    {
        return DB::transaction(fn (): bool => $this->scope->runAsOwner(function () use ($stepId): bool {
            $step = self::ready()->whereKey($stepId)->lock('for update skip locked')->first();
            if ($step === null) {
                return false;
            }
            $step->transitionTo(StepStatus::Queued);
            $this->recordEvent->handle(self::queuedEvent($step));

            return true;
        }));
    }

    /** @return Builder<RunStep> pending steps whose inputs are done, in runs the dispatcher works on */
    private static function ready(): Builder
    {
        return RunStep::query()
            ->where('status', StepStatus::Pending->value)
            ->whereIn('run_id', fn ($q) => $q->select('id')->from('workflow_runs')->whereIn('status', RunStatus::dispatchable()))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('step_dependencies as d')
                ->join('run_steps as u', 'u.id', '=', 'd.depends_on_step_id')
                ->whereColumn('d.step_id', 'run_steps.id')
                ->where(fn ($w) => $w->where('u.status', '<>', StepStatus::Completed->value)->orWhereNotNull('u.awaiting_approval_kind')));
    }

    /**
     * The first `step.queued` of a step row. Its id is derived from the step, so a repeat records
     * nothing; a later re-queue (owner resolution of a block) needs an id of its own.
     */
    public static function queuedEvent(RunStep $step): EventData
    {
        return new EventData(
            type: EventType::StepQueued,
            actor: 'system',
            summary: "Step {$step->key} queued for {$step->role_key}",
            source: EventSource::Laravel,
            payload: ['role' => $step->role_key, 'step' => $step->key, 'attempt' => $step->attempt],
            runId: $step->run_id,
            stepId: $step->id,
            roleKey: $step->role_key,
            clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
            id: EventIds::for("step:{$step->id}", 'queued'),
        );
    }
}
