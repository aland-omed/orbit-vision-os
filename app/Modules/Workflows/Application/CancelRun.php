<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Artifacts\Application\ArtifactApprovals;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\InterruptAgentStep;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a run (docs/WORKFLOWS.md, shared gates): the run and every open step (pending, queued,
 * running, blocked) become `cancelled`, the steps' capability tokens are revoked, open blockers are
 * resolved as `cancelled`, `run.cancelled` is recorded, and after commit the agent service is told
 * to abort each step that was running (InterruptAgentStep). A running step's reservation stays open
 * until its late completion reports what it spent (rule 7); one with no session id is released when
 * the interrupt confirms nothing ran (review M8). Idempotent: a finished run is left as it is.
 */
final readonly class CancelRun
{
    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent, private ArtifactApprovals $artifacts) {}

    /** @return bool true when this call cancelled the run */
    /** @param array<string, mixed> $attribution extra payload for `run.cancelled` (for example `via: director`, ADR 0013) */
    public function handle(string $runId, string $actor = 'system', ?string $userId = null, ?string $reason = null, array $attribution = []): bool
    {
        $result = DB::transaction(fn (): array => $this->scope->runAsOwner(function () use ($runId, $actor, $userId, $reason, $attribution): array {
            $interrupt = [];
            // Steps before the run, the order every other writer uses (step, then run), so this
            // cannot deadlock with a completion or a block. The second read, after the run lock,
            // also catches an attempt that recovery queued while this call waited.
            RunStep::query()->where('run_id', $runId)->whereIn('status', StepStatus::open())->orderBy('id')->lockForUpdate()->get();
            $run = WorkflowRun::query()->lockForUpdate()->findOrFail($runId);
            if ($run->runStatus()->isTerminal()) {
                return [false, []];
            }
            $now = CarbonImmutable::now();
            $steps = RunStep::query()->where('run_id', $run->id)->whereIn('status', StepStatus::open())->orderBy('id')->lockForUpdate()->get();
            $stepIds = [];
            foreach ($steps as $step) {
                if ($step->stepStatus() === StepStatus::Running) {
                    $interrupt[$step->id] = $step->start_count;
                }
                $step->transitionTo(StepStatus::Cancelled, ['finished_at' => $now]);
                $stepIds[] = $step->id;
            }
            $run->transitionTo(RunStatus::Cancelled, ['finished_at' => $now]);
            $stamp = $now->utc()->format('Y-m-d H:i:s.u\Z');
            DB::update('update capability_tokens set revoked_at = ? where run_id = ? and revoked_at is null', [$stamp, $run->id]);
            Blocker::query()->where('run_id', $run->id)->whereNull('resolved_at')->update(['resolution' => 'cancelled', 'resolved_at' => $now, 'resolved_by' => $userId]);
            // Owed approvals are withdrawn with the run (p1.approval): nobody decided them.
            DB::table('approvals')->where('run_id', $run->id)->where('status', 'pending')->update(['status' => 'cancelled', 'decided_at' => $now, 'updated_at' => $now]);
            // Their artifacts go back to draft: nobody decided them (p1.roles_v0).
            $this->artifacts->withdraw($run->id);

            $this->recordEvent->handle(new EventData(
                type: EventType::RunCancelled,
                actor: $actor,
                summary: mb_substr("Run {$run->definition_key} cancelled".($reason === null ? '' : ": {$reason}"), 0, 200),
                source: $actor === 'system' ? EventSource::Laravel : EventSource::Human,
                payload: ['cancelled_step_ids' => $stepIds, 'interrupted_step_ids' => array_keys($interrupt), 'reason' => $reason] + $attribution,
                runId: $run->id,
                clientId: $run->client_id === null ? null : ClientId::fromString($run->client_id),
                id: EventIds::for("run:{$run->id}", 'cancelled'),
            ));

            return [true, $interrupt];
        }));

        foreach ($result[1] as $stepId => $startCount) {
            DB::afterCommit(fn () => InterruptAgentStep::dispatch((string) $stepId, $startCount));
        }

        return $result[0];
    }
}
