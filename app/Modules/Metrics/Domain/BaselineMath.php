<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Domain;

/**
 * Baseline arithmetic, in code (never by a model): mean, sample standard deviation (n - 1), z-score,
 * and the anomaly rule with its minimum sample threshold.
 */
final class BaselineMath
{
    /** Fewest other posts a baseline needs before a post can be flagged. */
    public const MIN_SAMPLES = 5;

    /** |z| at or above this is an anomaly. */
    public const Z_THRESHOLD = 2.0;

    /** @param  list<float|int>  $values */
    public static function mean(array $values): float
    {
        return $values === [] ? 0.0 : array_sum($values) / count($values);
    }

    /**
     * Sample standard deviation; zero for fewer than two values.
     *
     * @param  list<float|int>  $values
     */
    public static function stddev(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $mean = self::mean($values);
        $sum = 0.0;
        foreach ($values as $v) {
            $sum += ($v - $mean) ** 2;
        }

        return sqrt($sum / ($n - 1));
    }

    /** @return float|null null when the deviation is zero (no spread to measure against) */
    public static function zScore(float $value, float $mean, float $stddev): ?float
    {
        return $stddev <= 0.0 ? null : ($value - $mean) / $stddev;
    }

    /**
     * Whether `$value` is an anomaly against the other posts' values.
     *
     * @param  list<float|int>  $others  the baseline sample, without the post itself
     * @return array{z: float, direction: 'above'|'below', mean: float, stddev: float, n: int}|null
     */
    public static function anomaly(float $value, array $others): ?array
    {
        if (count($others) < self::MIN_SAMPLES) {
            return null;
        }
        $mean = self::mean($others);
        $sd = self::stddev($others);
        $z = self::zScore($value, $mean, $sd);
        if ($z === null || abs($z) < self::Z_THRESHOLD) {
            return null;
        }

        return ['z' => $z, 'direction' => $z > 0 ? 'above' : 'below', 'mean' => $mean, 'stddev' => $sd, 'n' => count($others)];
    }
}
