<?php

declare(strict_types=1);

namespace App\Modules\Clients\Domain;

use Carbon\CarbonImmutable;

/**
 * The monthly periods of a contract. Period n starts at `starts_on` plus n months, always computed from
 * the original start so a 31st never drifts to the 28th for later months. Dates are calendar days in the
 * client's own timezone; no clock time is involved. `ends_on` is inclusive.
 */
final readonly class PeriodCalendar
{
    public const MAX_PERIODS = 120;

    private CarbonImmutable $starts;

    private ?CarbonImmutable $ends;

    public function __construct(string $startsOn, ?string $endsOn)
    {
        $this->starts = self::day($startsOn);
        $this->ends = $endsOn === null ? null : self::day($endsOn);
    }

    private static function day(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC') ?? throw new \InvalidArgumentException('Dates use the Y-m-d format.');
    }

    public function start(int $index): string
    {
        return $this->starts->addMonthsNoOverflow($index)->format('Y-m-d');
    }

    /** First day after period `index`, cut short by `ends_on`. */
    public function endExclusive(int $index): string
    {
        $next = $this->starts->addMonthsNoOverflow($index + 1);
        if ($this->ends !== null && $this->ends->addDay()->lessThan($next)) {
            return $this->ends->addDay()->format('Y-m-d');
        }

        return $next->format('Y-m-d');
    }

    /** The period index holding a day, or null when the day lies outside the contract. */
    public function indexFor(string $day): ?int
    {
        $date = self::day($day);
        if ($date->lessThan($this->starts) || ($this->ends !== null && $date->greaterThan($this->ends))) {
            return null;
        }
        $index = ($date->year - $this->starts->year) * 12 + ($date->month - $this->starts->month);
        if ($this->starts->addMonthsNoOverflow($index)->greaterThan($date)) {
            $index--;
        }

        return $index;
    }

    public function indexOfStart(string $periodStart): ?int
    {
        $index = $this->indexFor($periodStart);

        return $index !== null && $this->start($index) === $periodStart ? $index : null;
    }

    /** Index of the last period that has begun on `$today` (clipped to the contract), or null before it starts. */
    public function currentIndex(string $today): ?int
    {
        if ($today < $this->starts->format('Y-m-d')) {
            return null;
        }
        if ($this->ends !== null && $today > $this->ends->format('Y-m-d')) {
            $today = $this->ends->format('Y-m-d');
        }

        return $this->indexFor($today);
    }
}
