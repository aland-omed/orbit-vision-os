<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\DispatchReadySteps;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * After the owner resumes AI work: every step blocked with an open `paused` blocker is re-queued
 * (a new start, M4), the blocker resolved as `resumed`, and a run left with no open blocker goes
 * back to running, or to awaiting approval when a latest attempt owes one. Safe to run twice; does nothing while still paused.
 */
final readonly class ResumePausedSteps
{
    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent) {}

    /**
     * @param  string|null  $clientId  one resumed client's paused steps only (security review M2);
     *                                 null for the global resume. Either way a step whose client is
     *                                 still paused stays blocked.
     * @return list<string> ids of the steps re-queued
     */
    public function handle(?string $clientId = null): array
    {
        if ((bool) (SystemFlag::query()->find('ai_paused')?->value['paused'] ?? false)) {
            return [];
        }
        $blockers = $this->scope->runAsOwner(fn (): array => Blocker::query()->where('reason_code', 'paused')->whereNull('resolved_at')
            ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))
            ->where(fn ($q) => $q->whereNull('client_id')->orWhereNotIn('client_id', fn ($c) => $c->select('id')->from('clients')->whereNotNull('ai_paused_at')))
            ->orderBy('created_at')->pluck('id')->all());
        $queued = [];
        foreach ($blockers as $blockerId) {
            $stepId = DB::transaction(fn (): ?string => $this->scope->runAsOwner(function () use ($blockerId): ?string {
                $blocker = Blocker::query()->lockForUpdate()->find((string) $blockerId);
                if ($blocker === null || $blocker->resolved_at !== null) {
                    return null;
                }
                $step = RunStep::query()->lockForUpdate()->findOrFail($blocker->step_id);
                $blocker->update(['resolution' => 'resumed', 'resolved_at' => CarbonImmutable::now()]);
                if ($step->stepStatus() !== StepStatus::Blocked) {
                    return null;
                }
                $step->transitionTo(StepStatus::Queued, ['start_attempts' => 0]);
                $run = WorkflowRun::query()->lockForUpdate()->findOrFail($step->run_id);
                $open = Blocker::query()->where('run_id', $run->id)->whereNull('resolved_at')->exists();
                if ($run->runStatus() === RunStatus::Blocked && ! $open) {
                    // A latest attempt that owes an approval keeps the run waiting for it (L5).
                    $owed = DB::selectOne(
                        'select exists (select 1 from (select distinct on (key) awaiting_approval_kind from run_steps where run_id = ? order by key, attempt desc) latest where awaiting_approval_kind is not null) as owed',
                        [$run->id],
                    )->owed;
                    $run->transitionTo((bool) $owed ? RunStatus::AwaitingApproval : RunStatus::Running);
                }
                $this->recordEvent->handle(new EventData(
                    type: EventType::StepQueued,
                    actor: 'system',
                    summary: "Step {$step->key} queued again after the pause",
                    source: EventSource::Laravel,
                    payload: ['role' => $step->role_key, 'step' => $step->key, 'attempt' => $step->attempt, 'resumed' => true],
                    runId: $step->run_id,
                    stepId: $step->id,
                    roleKey: $step->role_key,
                    clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
                    id: EventIds::for("blocker:{$blocker->id}", 'resumed'),
                ));

                return $step->id;
            }));
            if ($stepId !== null) {
                $queued[] = $stepId;
            }
        }
        if ($queued !== []) {
            DispatchReadySteps::dispatch();
        }

        return $queued;
    }
}
