<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Creative\Domain\ConceptText;
use App\Modules\Creative\Infrastructure\OriginalityCheck;

/**
 * The reading shape of a `concept` artifact version: its concepts with the originality the platform
 * measured for that exact version (`originality_checks`, never a number a model wrote). A version with
 * no recorded check says `not_available` and why. Read under the caller's database scope.
 */
final class ConceptViews
{
    /** @return array<string, mixed> */
    public static function forArtifact(Artifact $artifact): array
    {
        $check = OriginalityCheck::query()->where('artifact_id', $artifact->id)->orderByDesc('created_at')->orderByDesc('id')->first();
        $originality = $check instanceof OriginalityCheck
            ? [
                'status' => $check->status,
                'reason' => $check->reason,
                'reason_code' => $check->reason_code,
                'window_days' => $check->window_days,
                'compared_against' => $check->compared_against,
                'flag_threshold' => (float) $check->flag_threshold,
                'checked_at' => $check->created_at->utc()->toIso8601ZuluString('microsecond'),
            ]
            : [
                'status' => 'not_available',
                'reason' => 'No originality check was recorded for this version.',
                'reason_code' => 'not_checked',
                'window_days' => (int) config('orbit.originality.window_days', 180),
                'compared_against' => 0,
                'flag_threshold' => (float) config('orbit.originality.flag_at', '0.850'),
                'checked_at' => null,
            ];
        $scores = [];
        if ($check instanceof OriginalityCheck && $check->status === 'scored') {
            foreach ($check->results as $r) {
                $scores[(string) ($r['concept_id'] ?? '')] = $r;
            }
        }
        $texts = array_column(ConceptText::from($artifact->content), null, 'id');
        $items = [];
        $concepts = $artifact->content['concepts'] ?? [];
        foreach (is_array($concepts) ? array_slice($concepts, 0, ConceptText::MAX) : [] as $i => $concept) {
            if (! is_array($concept)) {
                continue;
            }
            $id = is_string($concept['id'] ?? null) && $concept['id'] !== '' ? mb_substr($concept['id'], 0, 40) : 'c'.($i + 1);
            if (! isset($texts[$id])) {
                continue;
            }
            $score = $scores[$id] ?? null;
            $str = fn (string $k, int $max): ?string => is_string($concept[$k] ?? null) && trim($concept[$k]) !== '' ? mb_substr($concept[$k], 0, $max) : null;
            $items[] = [
                'id' => $id,
                'title' => $texts[$id]['title'],
                'hook' => $str('hook', 300),
                'big_idea' => $str('big_idea', 1000),
                'rationale' => $str('rationale', 1000),
                'formats' => array_values(array_filter(array_map(fn (mixed $f): ?string => is_string($f) ? mb_substr($f, 0, 40) : null, is_array($concept['formats'] ?? null) ? array_slice($concept['formats'], 0, 5) : []))),
                'risks' => array_values(array_filter(array_map(fn (mixed $f): ?string => is_string($f) ? mb_substr($f, 0, 300) : null, is_array($concept['risks'] ?? null) ? array_slice($concept['risks'], 0, 5) : []))),
                'similarity' => is_array($score) && is_numeric($score['max_similarity'] ?? null) ? (float) $score['max_similarity'] : null,
                'flagged' => is_array($score) && ($score['flagged'] ?? false) === true,
                'nearest' => is_array($score) && is_array($score['nearest'] ?? null) ? [
                    'artifact_id' => (string) ($score['nearest']['artifact_id'] ?? ''),
                    'concept_id' => (string) ($score['nearest']['concept_id'] ?? ''),
                    'title' => mb_substr((string) ($score['nearest']['title'] ?? ''), 0, 200),
                ] : null,
            ];
        }

        return [
            'artifact_id' => $artifact->id,
            'version' => $artifact->version,
            'items' => $items,
            'originality' => $originality,
        ];
    }
}
