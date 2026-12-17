<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Policy\Application\OptionalImagery;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\DispatchReadySteps;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\DB;

/** Explicit operator recovery of one selected run, never a generic unblock. */
final readonly class ResumeOptionalImagery
{
    private const ERROR = 'Separately billed provider execution is disabled; explicit owner configuration is required.';

    public function __construct(private DatabaseScope $scope, private OptionalImagery $optional, private EmergencyStop $stop, private RecordEvent $events) {}

    /** @return list<string> requeued step IDs */
    public function handle(string $runId): array
    {
        return $this->scope->runAsOwner(function () use ($runId): array {
            $ids = RunStep::query()->where('run_id', $runId)->where('key', 'imagery')->where('status', 'blocked')->where('start_count', 0)->whereNull('session_id')->pluck('id');
            $queued = [];
            foreach ($ids as $id) {
                if (! is_string($id)) {
                    throw new \UnexpectedValueException('Optional imagery step ID must be a string.');
                }
                $resumed = DB::transaction(function () use ($id): bool {
                    $step = RunStep::query()->lockForUpdate()->findOrFail($id);
                    $run = WorkflowRun::query()->lockForUpdate()->findOrFail($step->run_id);
                    if ($step->status !== 'blocked' || $step->start_count !== 0 || $step->session_id !== null
                        || $run->status !== 'blocked' || ! $this->optional->mayOmit($step)
                        || $this->stop->activeFor($step->client_id) !== null
                        || ! Client::query()->whereKey($step->client_id)->where('status', 'active')->exists()) {
                        return false;
                    }
                    $blockers = Blocker::query()->where('step_id', $step->id)->whereNull('resolved_at')->lockForUpdate()->get();
                    if ($blockers->count() !== 1 || $blockers->sole()->reason_code !== 'policy' || ($blockers->sole()->detail['error'] ?? null) !== self::ERROR) {
                        return false;
                    }
                    $blocker = $blockers->sole();
                    $blocker->update(['resolution' => 'optional_imagery_resumed', 'resolved_at' => now()]);
                    $step->transitionTo(StepStatus::Queued, ['start_attempts' => 0]);
                    if (! Blocker::query()->where('run_id', $run->id)->whereNull('resolved_at')->exists()) {
                        $run->transitionTo(RunStatus::Running);
                    }
                    $this->events->handle(new EventData(
                        type: EventType::StepQueued, actor: 'system', source: EventSource::Laravel,
                        summary: 'Optional imagery requeued; image generation remains unavailable',
                        payload: ['role' => $step->role_key, 'step' => $step->key, 'attempt' => $step->attempt, 'resumed' => true, 'image_status' => 'not_configured'],
                        runId: $run->id, stepId: $step->id, roleKey: $step->role_key,
                        clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
                        id: EventIds::for("blocker:{$blocker->id}", 'optional_imagery_resumed'),
                    ));
                    DB::afterCommit(fn () => DispatchReadySteps::dispatch());

                    return true;
                });
                if ($resumed) {
                    $queued[] = $id;
                }
            }

            return $queued;
        });
    }
}
