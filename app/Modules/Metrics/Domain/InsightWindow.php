<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Domain;

use Carbon\CarbonImmutable;

/** The capture windows: +1, +3, +7 and +28 days after publishing, and the story window inside 24 hours. */
enum InsightWindow: string
{
    case D1 = 'd1';
    case D3 = 'd3';
    case D7 = 'd7';
    case D28 = 'd28';
    case Story24h = 'story_24h';

    /** When the window is due, counted from the publish time. Stories are read at +22 hours, before they expire. */
    public function dueAt(CarbonImmutable $publishedAt): CarbonImmutable
    {
        return match ($this) {
            self::D1 => $publishedAt->addDay(),
            self::D3 => $publishedAt->addDays(3),
            self::D7 => $publishedAt->addDays(7),
            self::D28 => $publishedAt->addDays(28),
            self::Story24h => $publishedAt->addHours(22),
        };
    }

    /** @return list<self> */
    public static function forFormat(string $format): array
    {
        return $format === 'story' ? [self::Story24h] : [self::D1, self::D3, self::D7, self::D28];
    }
}
