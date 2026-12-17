<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Policy\Application\ExecutionReservations;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A running step that cannot succeed: invalid structured output, or the agent service refusing the
 * start. The step becomes `failed` with its error, its tokens are revoked, an open blocker (reason
 * `invalid_output` or `policy`) asks the owner to decide (retry, cancel), the run becomes
 * `blocked`, and `step.failed` is recorded last. Safe to run twice: a step that is no longer
 * running is left alone.
 */
final readonly class FailStep
{
    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent) {}

    /** @param array<string, mixed> $detail */
    public function handle(string $stepId, string $errorClass, string $blockerReason, string $summary, array $detail = [], bool $releaseReservation = false): bool
    {
        return DB::transaction(fn (): bool => $this->scope->runAsOwner(function () use ($stepId, $errorClass, $blockerReason, $summary, $detail, $releaseReservation): bool {
            $step = RunStep::query()->lockForUpdate()->findOrFail($stepId);
            if ($step->stepStatus() !== StepStatus::Running) {
                return false;
            }
            if ($releaseReservation) {
                app(ExecutionReservations::class)->releaseUnstarted($step);
            }
            $now = CarbonImmutable::now();
            $error = ['class' => $errorClass] + $detail;
            $step->transitionTo(StepStatus::Failed, ['error' => $error, 'finished_at' => $now]
                + ($releaseReservation && $step->reservation_released_at === null ? ['reservation_released_at' => $now] : []));
            DB::update('update capability_tokens set revoked_at = ? where step_id = ? and revoked_at is null', [$now->utc()->format('Y-m-d H:i:s.u\Z'), $step->id]);
            $blocker = Blocker::query()->create([
                'step_id' => $step->id,
                'run_id' => $step->run_id,
                'client_id' => $step->client_id,
                'reason_code' => $blockerReason,
                'detail' => $error,
            ]);
            BlockStep::blockRun($step->run_id);

            $this->recordEvent->handle(new EventData(
                type: EventType::StepFailed,
                actor: 'system',
                summary: mb_substr($summary, 0, 200),
                source: EventSource::Laravel,
                payload: ['error_class' => $errorClass, 'blocker_id' => $blocker->id, 'attempt' => $step->attempt],
                runId: $step->run_id,
                stepId: $step->id,
                roleKey: $step->role_key,
                clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
                id: EventIds::for("step:{$step->id}", 'failed'),
            ));

            return true;
        }));
    }
}
