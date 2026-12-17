<?php

declare(strict_types=1);

namespace App\Modules\Occasions\Domain;

use Carbon\CarbonImmutable;

/**
 * Resolves a registry date rule to a date for one Gregorian year (p7.occasions).
 *
 * The invariant: a date that depends on an announcement (`requires_announcement`) or on the moon
 * (Hijri) is never `confirmed` unless an announcement for that year is recorded with its source.
 */
final class OccasionDates
{
    /**
     * @param  array<string, mixed>  $rule  the `date_rule` of the occasion
     * @param  array{date: string, source_url: string, announced_on: string, recorded_by: string}|null  $announcement
     */
    public static function resolve(array $rule, bool $requiresAnnouncement, int $year, ?array $announcement = null): OccasionDate
    {
        if ($announcement !== null) {
            return new OccasionDate(OccasionDate::CONFIRMED, $announcement['date'], null, 'announcement', $announcement);
        }

        $kind = $rule['kind'] ?? null;
        if ($kind === 'hijri') {
            $dates = HijriCalendar::gregorianDatesIn($year, (int) $rule['month'], (int) $rule['day']);
            if ($dates === []) {
                return new OccasionDate(OccasionDate::UNKNOWN, null, null, 'hijri_estimate');
            }

            return self::tentative($dates[0], 'hijri_estimate');
        }

        $date = null;
        if ($kind === 'fixed') {
            $date = sprintf('%04d-%02d-%02d', $year, (int) $rule['month'], (int) $rule['day']);
        } elseif ($kind === 'dated') {
            foreach ((array) ($rule['dates'] ?? []) as $listed) {
                if (is_string($listed) && str_starts_with($listed, (string) $year)) {
                    $date = $listed;
                    break;
                }
            }
        }
        if ($date === null) {
            return new OccasionDate(OccasionDate::UNKNOWN, null, null, 'rule');
        }

        return $requiresAnnouncement
            ? self::tentative(CarbonImmutable::parse($date, 'UTC'), 'rule')
            : new OccasionDate(OccasionDate::CONFIRMED, $date, null, 'rule');
    }

    private static function tentative(CarbonImmutable $date, string $basis): OccasionDate
    {
        return new OccasionDate(OccasionDate::TENTATIVE, $date->format('Y-m-d'), [$date->subDay()->format('Y-m-d'), $date->addDay()->format('Y-m-d')], $basis);
    }
}
