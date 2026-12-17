<?php

declare(strict_types=1);

namespace App\Modules\Radar\Domain;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** ISO week labels (`2026-W45`) in the scheduler timezone: the idempotency unit of the weekly radar. */
final class IsoWeek
{
    public static function of(CarbonImmutable $at, ?string $timezone = null): string
    {
        $local = $at->setTimezone($timezone ?? self::timezone());

        return sprintf('%04d-W%02d', $local->isoWeekYear, $local->isoWeek);
    }

    public static function timezone(): string
    {
        return (string) (config('app.schedule_timezone') ?? config('app.timezone'));
    }

    /** Monday 00:00 of the week, in the given timezone. */
    public static function start(string $week, ?string $timezone = null): CarbonImmutable
    {
        if (preg_match('/^(\d{4})-W(\d{2})$/', $week, $m) !== 1 || (int) $m[2] < 1 || (int) $m[2] > 53) {
            throw new InvalidArgumentException("Bad ISO week {$week}.");
        }

        return CarbonImmutable::now($timezone ?? self::timezone())->setISODate((int) $m[1], (int) $m[2], 1)->startOfDay();
    }

    public static function valid(string $week): bool
    {
        return preg_match('/^\d{4}-W(0[1-9]|[1-4]\d|5[0-3])$/', $week) === 1;
    }
}
