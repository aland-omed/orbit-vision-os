<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Workflows\Domain\ScheduledJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Runs one occurrence of a registered schedule, at least once and at most MAX_ATTEMPTS times: the
 * `schedule_runs` row (`{schedule}:{occurrence}`) is claimed before the job runs. A claim can be
 * taken again only when the earlier attempt failed or was abandoned (still `running` after
 * LEASE_MINUTES), so a crash or a failing job is retried, while a healthy run is never doubled.
 * Jobs must therefore be idempotent per occurrence.
 */
final class RunSchedule
{
    public const MAX_ATTEMPTS = 3;

    public const LEASE_MINUTES = 15;

    /** A failed occurrence waits BACKOFF_MINUTES × attempts before the next try. */
    public const BACKOFF_MINUTES = 5;

    /** @return bool true when this call ran the occurrence */
    public function handle(string $scheduleKey, CarbonImmutable $occurrence): bool
    {
        $job = app(self::jobClass($scheduleKey));
        if (! $job instanceof ScheduledJob) {
            throw new InvalidArgumentException("The job for {$scheduleKey} is not a ScheduledJob.");
        }

        $at = $occurrence->utc()->startOfMinute();
        $key = "{$scheduleKey}:{$at->toIso8601ZuluString()}";
        $claim = DB::selectOne(
            "insert into schedule_runs (id, schedule_key, occurrence_at, status, idempotency_key, attempts, created_at, updated_at)
             values (?, ?, ?, 'running', ?, 1, now(), now())
             on conflict (idempotency_key) do update set status = 'running', attempts = schedule_runs.attempts + 1, updated_at = now()
               where schedule_runs.attempts < ?
                 and ((schedule_runs.status = 'failed' and schedule_runs.updated_at < now() - make_interval(mins => ? * schedule_runs.attempts))
                   or (schedule_runs.status = 'running' and schedule_runs.updated_at < now() - make_interval(mins => ?)))
             returning attempts",
            [(string) Str::uuid7(), $scheduleKey, $at->format('Y-m-d H:i:s\Z'), $key, self::MAX_ATTEMPTS, self::BACKOFF_MINUTES, self::LEASE_MINUTES],
        );
        if ($claim === null) {
            return false;
        }

        try {
            $job->handle($at);
            DB::update("update schedule_runs set status = 'completed', updated_at = now() where idempotency_key = ?", [$key]);
        } catch (Throwable $e) {
            DB::update("update schedule_runs set status = 'failed', updated_at = now() where idempotency_key = ?", [$key]);
            $level = $claim->attempts >= self::MAX_ATTEMPTS ? 'error' : 'warning';
            Log::log($level, 'scheduled job failed', ['schedule' => $scheduleKey, 'occurrence_at' => $at->toIso8601ZuluString(), 'attempt' => $claim->attempts, 'final' => $level === 'error', 'exception' => $e::class, 'code' => (string) $e->getCode()]);
            throw $e;
        }

        return true;
    }

    /** @return class-string */
    private static function jobClass(string $scheduleKey): string
    {
        foreach ((array) config('orbit.schedules') as $candidate) {
            if (is_array($candidate) && ($candidate['key'] ?? null) === $scheduleKey && is_string($candidate['job'] ?? null) && class_exists($candidate['job'])) {
                return $candidate['job'];
            }
        }
        throw new InvalidArgumentException("Unknown schedule {$scheduleKey}.");
    }
}
