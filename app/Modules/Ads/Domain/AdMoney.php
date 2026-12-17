<?php

declare(strict_types=1);

namespace App\Modules\Ads\Domain;

use InvalidArgumentException;

/** Decimal amounts as integer minor units (two decimals), so ceilings are compared exactly. */
final class AdMoney
{
    public static function cents(string $amount): int
    {
        if (preg_match('/\A(\d{1,10})(?:\.(\d{1,2}))?\z/', trim($amount), $m) !== 1) {
            throw new InvalidArgumentException('Not a valid amount.');
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    public static function format(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
