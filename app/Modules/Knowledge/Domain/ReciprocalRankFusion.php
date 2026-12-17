<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Domain;

/**
 * Reciprocal rank fusion: score(id) = sum over rankings of 1 / (K + rank), rank starting at 1.
 * Deterministic: equal scores order by id. An id absent from a ranking adds nothing for it.
 */
final class ReciprocalRankFusion
{
    public const K = 60;

    /**
     * @param  array<string, list<string>>  $rankings  named rankings, best first
     * @return list<array{id: string, score: float, ranks: array<string, int|null>}>
     */
    public static function fuse(array $rankings): array
    {
        $scores = [];
        $ranks = [];
        foreach ($rankings as $name => $ids) {
            foreach (array_values(array_unique($ids)) as $index => $id) {
                $scores[$id] = ($scores[$id] ?? 0.0) + 1 / (self::K + $index + 1);
                $ranks[$id][$name] = $index + 1;
            }
        }
        $out = [];
        foreach ($scores as $id => $score) {
            $id = (string) $id;
            $named = [];
            foreach (array_keys($rankings) as $name) {
                $named[(string) $name] = $ranks[$id][$name] ?? null;
            }
            $out[] = ['id' => $id, 'score' => round($score, 8), 'ranks' => $named];
        }
        usort($out, fn (array $a, array $b): int => [$b['score'], $a['id']] <=> [$a['score'], $b['id']]);

        return $out;
    }
}
