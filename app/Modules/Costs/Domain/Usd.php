<?php

declare(strict_types=1);

namespace App\Modules\Costs\Domain;

use InvalidArgumentException;
use Stringable;

/**
 * Non-negative US dollar amount with six decimals, matching `numeric(12,6)`. Arithmetic uses
 * bcmath on strings, never floats; finer inputs round half up to the micro-dollar.
 */
final readonly class Usd implements Stringable
{
    public const SCALE = 6;

    /** @param numeric-string $amount */
    private function __construct(public string $amount) {}

    public static function of(string|int|float $value): self
    {
        $string = is_float($value) ? self::fromFloat($value) : (string) $value;
        // At most 999,999.999999: what numeric(12,6) can store. A larger configured or client
        // limit is rejected here and the step is blocked with reason `policy`, not overflowed in SQL.
        if (! is_numeric($string) || preg_match('/^\d{1,6}(\.\d{1,12})?$/', $string) !== 1 || bccomp($string, '999999.9999995', 7) >= 0) {
            throw new InvalidArgumentException("Invalid USD amount {$string}.");
        }

        // Round half up: bcmath truncates, so add half a micro-dollar first (amounts are non-negative).
        return new self(bcadd(bcadd($string, '0.0000005', 7), '0', self::SCALE));
    }

    public static function zero(): self
    {
        return new self(bcadd('0', '0', self::SCALE));
    }

    public function plus(self $other): self
    {
        return new self(bcadd($this->amount, $other->amount, self::SCALE));
    }

    /** The difference, floored at zero. */
    public function minusFloorZero(self $other): self
    {
        $diff = bcsub($this->amount, $other->amount, self::SCALE);

        return bccomp($diff, '0', self::SCALE) === 1 ? new self($diff) : self::zero();
    }

    public function isZero(): bool
    {
        return bccomp($this->amount, '0', self::SCALE) === 0;
    }

    public function greaterThan(self $other): bool
    {
        return bccomp($this->amount, $other->amount, self::SCALE) === 1;
    }

    public function __toString(): string
    {
        return $this->amount;
    }

    /** SDK cost estimates arrive as JSON numbers; keep their decimal digits, not binary noise. */
    private static function fromFloat(float $value): string
    {
        if ($value < 0 || ! is_finite($value)) {
            throw new InvalidArgumentException('USD amount must be a finite non-negative number.');
        }

        return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') ?: '0';
    }
}
