<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Application;

/** Reads the items of a `monthly_plan` strategy artifact's content (or step output) into a clean shape. */
final class PlanItems
{
    public const FILMED = ['reel', 'video'];

    /**
     * @param  array<mixed>  $content
     * @return list<array{index: int, date: string, kind: string, title: string}>
     */
    public static function from(array $content): array
    {
        $out = [];
        foreach (array_values(is_array($content['items'] ?? null) ? $content['items'] : []) as $i => $item) {
            if (! is_array($item) || ! is_string($item['date'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $item['date']) !== 1) {
                continue;
            }
            $kind = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) ($item['format'] ?? ''))), '_');
            $kind = preg_match('/^[a-z]/', $kind) === 1 ? substr($kind, 0, 40) : 'post';
            $direction = is_string($item['direction'] ?? null) ? trim($item['direction']) : '';
            $title = mb_substr($direction !== '' ? $direction : ucfirst($kind), 0, 190);
            $out[] = ['index' => $i, 'date' => $item['date'], 'kind' => $kind, 'title' => $title];
        }

        return $out;
    }
}
