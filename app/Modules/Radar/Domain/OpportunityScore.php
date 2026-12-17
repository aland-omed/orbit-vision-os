<?php

declare(strict_types=1);

namespace App\Modules\Radar\Domain;

use Carbon\CarbonImmutable;

/**
 * Opportunity scoring in code (W10, p7.radar). The model's classification is advisory input to
 * `relevance` only; evidence, timing and certainty come from persisted facts. Pure and deterministic.
 */
final class OpportunityScore
{
    public const WEIGHTS = ['relevance' => 0.40, 'evidence' => 0.25, 'timing' => 0.20, 'certainty' => 0.15];

    public const FIT = ['high' => 100, 'medium' => 60, 'low' => 25, 'none' => 0];

    /** Relevance when no classification exists yet; the score is labeled `classified: false`. */
    public const UNCLASSIFIED_RELEVANCE = 40;

    public const CERTAINTY = ['confirmed' => 100, 'tentative' => 50, 'claim' => 60];

    private const TIER = ['official' => 100, 'press' => 70, 'other' => 40];

    private const HUMAN = 60;

    /**
     * @param  list<array<string, mixed>>  $evidence  entries with `kind` (registry|web|human), `trust_tier`, `fetched_at`
     * @param  string  $certainty  confirmed, tentative or claim
     * @return array{scores: array<string, mixed>, total: float}
     */
    public static function compute(?string $fit, array $evidence, ?int $leadTimeDays, string $certainty, CarbonImmutable $now): array
    {
        $classified = $fit !== null && isset(self::FIT[$fit]);
        $relevance = $classified ? self::FIT[$fit] : self::UNCLASSIFIED_RELEVANCE;
        $evidenceScore = self::evidence($evidence, $now);
        $timing = self::timing($leadTimeDays);
        $certaintyScore = self::CERTAINTY[$certainty] ?? self::CERTAINTY['claim'];

        $total = $relevance * self::WEIGHTS['relevance'] + $evidenceScore * self::WEIGHTS['evidence'] + $timing * self::WEIGHTS['timing'] + $certaintyScore * self::WEIGHTS['certainty'];

        return [
            'scores' => ['relevance' => $relevance, 'evidence' => $evidenceScore, 'timing' => $timing, 'certainty' => $certaintyScore, 'weights' => self::WEIGHTS, 'classified' => $classified],
            'total' => round($total, 2),
        ];
    }

    /** @param list<array<string, mixed>> $evidence */
    private static function evidence(array $evidence, CarbonImmutable $now): int
    {
        $best = 0;
        $recent = false;
        foreach ($evidence as $item) {
            $kind = $item['kind'] ?? 'web';
            $tier = is_string($item['trust_tier'] ?? null) ? $item['trust_tier'] : 'other';
            $value = $kind === 'human' ? self::HUMAN : (self::TIER[$tier] ?? self::TIER['other']);
            $best = max($best, $value);
            if ($kind !== 'registry' && is_string($item['fetched_at'] ?? null)) {
                $at = CarbonImmutable::parse($item['fetched_at']);
                $recent = $recent || ($at->greaterThanOrEqualTo($now->subDays(7)) && $at->lessThanOrEqualTo($now->addMinutes(5)));
            }
        }

        return $best === 0 ? 0 : min(100, $best + ($recent ? 10 : 0));
    }

    private static function timing(?int $days): int
    {
        return match (true) {
            $days === null => 30,
            $days >= 14 && $days <= 45 => 100,
            ($days >= 7 && $days <= 13) || ($days >= 46 && $days <= 90) => 60,
            $days >= 3 && $days <= 6 => 30,
            default => 10,
        };
    }
}
