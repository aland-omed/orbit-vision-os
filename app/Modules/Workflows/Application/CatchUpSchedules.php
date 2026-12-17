<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Policy\Infrastructure\SystemFlag;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The single runner for registered schedules (ADR 0012), run every minute by the scheduler and once
 * on boot by `orbit:recover`. For each enabled schedule it runs the latest occurrence that is due
 * since the scheduler's last heartbeat. When the scheduler was stopped or the Mac slept, the missed
 * occurrences collapse to that one run. It also retries occurrences that failed or were abandoned.
 *
 * Cron expressions are evaluated in the scheduler timezone (`app.schedule_timezone`, else
 * `app.timezone`); occurrence keys are stored in UTC. One failing schedule never stops the others,
 * and the heartbeat is always written.
 */
final readonly class CatchUpSchedules
{
    public const HEARTBEAT_KEY = 'scheduler.last_heartbeat_at';

    /** Bound on counting missed occurrences for the report; the catch-up itself runs once. */
    private const MAX_COUNTED = 10_000;

    public function __construct(private RunSchedule $run) {}

    /** @return list<array{key: string, missed: int, ran: string|null, retried: list<string>, error: string|null}> */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $last = self::lastHeartbeat();
        $timezone = (string) (config('app.schedule_timezone') ?? config('app.timezone'));
        $report = [];

        try {
            foreach ((array) config('orbit.schedules') as $schedule) {
                if (! is_array($schedule) || ! ($schedule['enabled'] ?? false) || ! is_string($schedule['key'] ?? null) || ! is_string($schedule['cron'] ?? null)) {
                    continue;
                }
                $report[] = $this->one($schedule['key'], $schedule['cron'], $timezone, $last, $now);
            }
        } finally {
            self::beat($now);
        }

        return $report;
    }

    /** @return array{key: string, missed: int, ran: string|null, retried: list<string>, error: string|null} */
    private function one(string $key, string $expression, string $timezone, ?CarbonImmutable $last, CarbonImmutable $now): array
    {
        $entry = ['key' => $key, 'missed' => 0, 'ran' => null, 'retried' => [], 'error' => null];
        try {
            $cron = new CronExpression($expression);
            $latest = CarbonImmutable::instance($cron->getPreviousRunDate($now->setTimezone($timezone), 0, true, $timezone))->utc();

            if ($last !== null && $latest->greaterThan($last)) {
                $at = $latest;
                while ($at->greaterThan($last) && $entry['missed'] < self::MAX_COUNTED) {
                    $entry['missed']++;
                    $at = CarbonImmutable::instance($cron->getPreviousRunDate($at->setTimezone($timezone), 0, false, $timezone))->utc();
                }
                if ($this->run->handle($key, $latest)) {
                    $entry['ran'] = $latest->toIso8601ZuluString();
                }
            }

            // An occurrence that failed or was abandoned is superseded once a newer one has run or
            // is running: catch-up collapses to the latest, so the old one is skipped, not repeated.
            DB::update(
                "update schedule_runs old set status = 'skipped', updated_at = now()
                 where old.schedule_key = ? and (old.status = 'failed' or (old.status = 'running' and old.updated_at < now() - make_interval(mins => ?)))
                   and exists (select 1 from schedule_runs newer where newer.schedule_key = old.schedule_key
                               and newer.occurrence_at > old.occurrence_at and newer.status in ('completed', 'running'))",
                [$key, RunSchedule::LEASE_MINUTES],
            );
            // The latest occurrence, if it failed or was abandoned, gets another attempt after a backoff.
            $retryable = DB::select(
                "select occurrence_at from schedule_runs where schedule_key = ? and attempts < ?
                   and (status = 'failed' or (status = 'running' and updated_at < now() - make_interval(mins => ?)))
                   and updated_at < now() - make_interval(mins => ? * attempts)
                 order by occurrence_at",
                [$key, RunSchedule::MAX_ATTEMPTS, RunSchedule::LEASE_MINUTES, RunSchedule::BACKOFF_MINUTES],
            );
            foreach ($retryable as $row) {
                $occurrence = CarbonImmutable::parse((string) $row->occurrence_at)->utc();
                if ($this->run->handle($key, $occurrence)) {
                    $entry['retried'][] = $occurrence->toIso8601ZuluString();
                }
            }
        } catch (Throwable $e) {
            $entry['error'] = $e->getMessage();
            Log::error('schedule catch-up failed', ['schedule' => $key, 'exception' => $e::class, 'code' => (string) $e->getCode()]);
        }

        return $entry;
    }

    public static function beat(CarbonImmutable $at): void
    {
        SystemFlag::query()->updateOrCreate(['key' => self::HEARTBEAT_KEY], ['value' => ['at' => $at->utc()->toIso8601ZuluString()]]);
    }

    public static function lastHeartbeat(): ?CarbonImmutable
    {
        $value = SystemFlag::query()->find(self::HEARTBEAT_KEY)?->value['at'] ?? null;

        return is_string($value) ? CarbonImmutable::parse($value)->utc() : null;
    }
}
