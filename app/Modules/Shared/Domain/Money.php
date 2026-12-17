<?php

declare(strict_types=1);

namespace App\Modules\Shared\Domain;

use InvalidArgumentException;

/**
 * An amount of money as an exact integer count of the currency's minor unit. Never a float.
 */
final readonly class Money
{
    /** Minor-unit exponent per supported currency (ISO 4217). */
    private const EXPONENTS = ['USD' => 2, 'EUR' => 2, 'IQD' => 3];

    private function __construct(public int $minor, public string $currency)
    {
        if ($minor < 0) {
            throw new InvalidArgumentException('Money cannot be negative.');
        }
    }

    /** @return list<string> */
    public static function currencies(): array
    {
        return array_keys(self::EXPONENTS);
    }

    public static function ofMinor(int $minor, string $currency): self
    {
        self::exponent($currency);

        return new self($minor, $currency);
    }

    /** Parses a plain decimal such as "1500" or "1500.50"; more places than the currency has is refused. */
    public static function fromDecimal(string $amount, string $currency): self
    {
        $exponent = self::exponent($currency);
        if (preg_match('/^(\d{1,15})(?:\.(\d{1,'.$exponent.'}))?$/', $amount, $m) !== 1) {
            throw new InvalidArgumentException("Amount must be a non-negative decimal with at most {$exponent} places.");
        }
        $fraction = str_pad($m[2] ?? '', $exponent, '0');

        return new self((int) ($m[1].$fraction), $currency);
    }

    public function amount(): string
    {
        $exponent = self::exponent($this->currency);
        $digits = str_pad((string) $this->minor, $exponent + 1, '0', STR_PAD_LEFT);

        return substr($digits, 0, -$exponent).'.'.substr($digits, -$exponent);
    }

    /** @return array{amount: string, currency: string, minor: int} */
    public function toArray(): array
    {
        return ['amount' => $this->amount(), 'currency' => $this->currency, 'minor' => $this->minor];
    }

    private static function exponent(string $currency): int
    {
        return self::EXPONENTS[$currency] ?? throw new InvalidArgumentException("Unsupported currency {$currency}.");
    }
}
