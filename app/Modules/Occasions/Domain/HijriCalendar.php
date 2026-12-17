<?php

declare(strict_types=1);

namespace App\Modules\Occasions\Domain;

use Carbon\CarbonImmutable;

/**
 * Tabular Islamic (civil) calendar arithmetic. It is an estimate: the real month starts with the
 * moon sighting, announced the evening before, so the Gregorian result can be one day off. Callers
 * must present it as tentative (OccasionDates); nothing here is ever "confirmed".
 */
final class HijriCalendar
{
    /** Julian day number of 1 Muharram of Hijri year 1 (civil epoch, 16 July 622 Julian). */
    private const EPOCH = 1948440;

    /**
     * Gregorian dates in the given Gregorian year on which the Hijri month and day fall (one date,
     * or two when the Hijri date recurs within the same Gregorian year).
     *
     * @return list<CarbonImmutable>
     */
    public static function gregorianDatesIn(int $gregorianYear, int $hijriMonth, int $hijriDay): array
    {
        $approx = (int) floor(($gregorianYear - 622) * 33 / 32);
        $dates = [];
        for ($hy = $approx - 1; $hy <= $approx + 2; $hy++) {
            if ($hijriDay > self::monthLength($hy, $hijriMonth)) {
                continue;
            }
            $date = self::toGregorian($hy, $hijriMonth, $hijriDay);
            if ((int) $date->format('Y') === $gregorianYear) {
                $dates[] = $date;
            }
        }
        usort($dates, fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);

        return $dates;
    }

    public static function toGregorian(int $year, int $month, int $day): CarbonImmutable
    {
        $jdn = $day + intdiv(59 * ($month - 1) + 1, 2) + ($year - 1) * 354 + intdiv(3 + 11 * $year, 30) + self::EPOCH - 1;

        return self::fromJdn($jdn);
    }

    public static function isLeapYear(int $year): bool
    {
        return (14 + 11 * $year) % 30 < 11;
    }

    public static function monthLength(int $year, int $month): int
    {
        if ($month === 12) {
            return self::isLeapYear($year) ? 30 : 29;
        }

        return $month % 2 === 1 ? 30 : 29;
    }

    private static function fromJdn(int $jdn): CarbonImmutable
    {
        $a = $jdn + 32044;
        $b = intdiv(4 * $a + 3, 146097);
        $c = $a - intdiv(146097 * $b, 4);
        $d = intdiv(4 * $c + 3, 1461);
        $e = $c - intdiv(1461 * $d, 4);
        $m = intdiv(5 * $e + 2, 153);
        $day = $e - intdiv(153 * $m + 2, 5) + 1;
        $month = $m + 3 - 12 * intdiv($m, 10);
        $year = 100 * $b + $d - 4800 + intdiv($m, 10);

        return CarbonImmutable::parse(sprintf('%04d-%02d-%02d', $year, $month, $day), 'UTC');
    }
}
