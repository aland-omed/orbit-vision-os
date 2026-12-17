<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Recovery after a crash, a restart or a sleeping machine (docs/ARCHITECTURE.md,
 * recovery): a running step whose last heartbeat (or start, if it never beat) is older than
 * STALE_AFTER_SECONDS is marked `interrupted`, and a new attempt with the same inputs is queued and
 * announced with `step.recovered`. After MAX_ATTEMPTS (or the definition step's lower
 * `retry.max_attempts`) the step is blocked with reason `recovery` instead. Approved artifacts are
 * never touched.
 *
 * The interrupted attempt's capability tokens are revoked, so a partitioned or resumed agent cannot
 * keep calling tools; its budget reservation stays open (its spend is unknown) until costs are
 * reported or the owner releases it.
 *
 * Safe to run twice and from several processes: each step is handled in its own transaction under
 * `FOR UPDATE SKIP LOCKED`, and a recovered step is no longer `running`. A step that fails to
 * recover is logged and does not stop the others.
 */
final readonly class RecoverInterruptedRuns
{
    public const STALE_AFTER_SECONDS = 120;

    public const MAX_ATTEMPTS = 3;

    /**
     * When the step last showed life: its newest heartbeat or (re)start, whichever is later, so an
     * old heartbeat from before a block never makes a freshly restarted step look stale.
     */
    private const LAST_SIGN_OF_LIFE = 'coalesce(greatest(heartbeat_at, started_at), updated_at)';

    public function __construct(private DatabaseScope $scope, private RecordEvent $recordEvent, private BlockStep $block, private WorkflowDefinitions $definitions) {}

    /** @return array{recovered: list<string>, exhausted: list<string>} new step ids, and blocked step ids */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $cutoff = $now->subSeconds(self::STALE_AFTER_SECONDS)->utc()->format('Y-m-d H:i:s.u\Z');
        $stale = $this->scope->runAsOwner(fn (): array => RunStep::query()
            ->where('status', 'running')
            // A starting step (dispatcher start, no session id yet) belongs to the dispatcher's
            // start retries (docs/PROTOCOLS.md section 9), not to recovery.
            ->where(fn ($q) => $q->whereNotNull('session_id')->orWhere('start_count', 0))
            ->whereRaw(self::LAST_SIGN_OF_LIFE.' < ?', [$cutoff])
            ->orderBy('started_at')
            ->pluck('id')
            ->all());

        $result = ['recovered' => [], 'exhausted' => []];
        foreach ($stale as $stepId) {
            try {
                $outcome = $this->recoverOne((string) $stepId, $cutoff, $now);
            } catch (Throwable $e) {
                Log::error('step recovery failed', ['step_id' => $stepId, 'error_class' => $e::class, 'code' => $e->getCode()]);

                continue;
            }
            if ($outcome !== null) {
                $result[$outcome[0]][] = $outcome[1];
            }
        }

        return $result;
    }

    /** @return array{0: 'recovered'|'exhausted', 1: string}|null */
    private function recoverOne(string $stepId, string $cutoff, CarbonImmutable $now): ?array
    {
        return DB::transaction(fn (): ?array => $this->scope->runAsOwner(function () use ($stepId, $cutoff, $now): ?array {
            // Re-check under the lock: the step may have beaten, finished or been taken meanwhile.
            $step = RunStep::query()->whereKey($stepId)->where('status', 'running')
                ->where(fn ($q) => $q->whereNotNull('session_id')->orWhere('start_count', 0))
                ->whereRaw(self::LAST_SIGN_OF_LIFE.' < ?', [$cutoff])
                ->lock('for update skip locked')->first();
            if ($step === null) {
                return null;
            }
            $lastSign = DB::selectOne('select ('.self::LAST_SIGN_OF_LIFE.')::text as v from run_steps where id = ?', [$step->id])->v;
            $detail = ['reason' => 'heartbeat_lost', 'last_heartbeat_at' => is_string($lastSign) ? CarbonImmutable::parse($lastSign)->toIso8601ZuluString() : null, 'attempt' => $step->attempt];

            return $this->retry($step, $detail, $now);
        }));
    }

    /**
     * Ends a running attempt whose session is gone and queues the next one with the same inputs
     * (`step.recovered`), or blocks the step with reason `recovery` once its attempts are used up.
     * The caller holds the step's lock in a transaction under owner scope. Also used by
     * ReportStepFailure when the agent reports an interrupted session (service shutdown).
     *
     * @param  array<string, mixed>  $detail  stored on the step (and the blocker)
     * @param  array<string, mixed>|null  $eventDetail  what the events carry instead; agent-written
     *                                                  text never reaches events (security review M4)
     * @return array{0: 'recovered'|'exhausted', 1: string}
     */
    public function retry(RunStep $step, array $detail, CarbonImmutable $now, ?array $eventDetail = null): array
    {
        // The lost session's tokens stop working now, whatever happens next.
        DB::update('update capability_tokens set revoked_at = ? where step_id = ? and revoked_at is null', [$now->utc()->format('Y-m-d H:i:s.u\Z'), $step->id]);

        if ($step->attempt >= $this->maxAttempts($step)) {
            $step->update(['finished_at' => $now, 'error' => $detail]);
            $this->block->handle($step, 'recovery', "Step lost its agent {$step->attempt} times; blocked for owner decision", $detail, $eventDetail);

            return ['exhausted', $step->id];
        }

        $step->update(['status' => 'interrupted', 'finished_at' => $now, 'error' => $detail]);
        $retry = RunStep::query()->create([
            'run_id' => $step->run_id,
            // Set explicitly: the trigger fills it in the database, not on this in-memory model.
            'client_id' => $step->client_id,
            'key' => $step->key,
            'role_key' => $step->role_key,
            'status' => 'queued',
            'attempt' => $step->attempt + 1,
            'input_hash' => $step->input_hash,
            'context_pack_id' => $step->context_pack_id,
            'prompt_version' => $step->prompt_version,
            'consultation_id' => $step->consultation_id,
            'parallel_group' => $step->parallel_group,
        ]);
        // The new attempt waits on what the old one waited on, and dependents now wait on it.
        DB::insert('insert into step_dependencies (step_id, depends_on_step_id) select ?, depends_on_step_id from step_dependencies where step_id = ?', [$retry->id, $step->id]);
        DB::update('update step_dependencies set depends_on_step_id = ? where depends_on_step_id = ?', [$retry->id, $step->id]);

        $this->recordEvent->handle(new EventData(
            type: EventType::StepRecovered,
            actor: 'system',
            summary: "Step {$step->key} lost its agent; attempt {$retry->attempt} queued",
            source: EventSource::Laravel,
            payload: ['previous_step_id' => $step->id, 'retry_count' => $step->attempt] + ($eventDetail ?? $detail),
            runId: $retry->run_id,
            stepId: $retry->id,
            roleKey: $retry->role_key,
            clientId: $retry->client_id === null ? null : ClientId::fromString($retry->client_id),
        ));

        return ['recovered', $retry->id];
    }

    /** The definition step's retry cap, never above MAX_ATTEMPTS; MAX_ATTEMPTS when it is unknown. */
    private function maxAttempts(RunStep $step): int
    {
        try {
            return min(self::MAX_ATTEMPTS, $this->definitions->stepFor($step)->maxAttempts);
        } catch (InvalidArgumentException) {
            return self::MAX_ATTEMPTS; // definition not loaded (runs created before the engine)
        }
    }
}
