<?php

declare(strict_types=1);

namespace App\Modules\Production\Domain;

/**
 * Content rules of a `production_brief` artifact (docs/API-CONTRACTS.md "Phase 4 production"). Returns the
 * first problem as a readable sentence, or null when the brief is usable by a videographer and an editor.
 */
final class ProductionBrief
{
    /** @param array<mixed> $c */
    public static function problem(array $c): ?string
    {
        foreach (['script_artifact_id', 'lighting_notes', 'camera_notes', 'location', 'upload_target'] as $field) {
            if (! is_string($c[$field] ?? null) || trim($c[$field]) === '' || mb_strlen($c[$field]) > 2000) {
                return "{$field} must be a text of 1 to 2000 characters.";
            }
        }
        $shots = $c['shot_list'] ?? null;
        if (! is_array($shots) || ! array_is_list($shots) || $shots === [] || count($shots) > 60) {
            return 'shot_list must hold 1 to 60 shots.';
        }
        $ids = [];
        foreach ($shots as $i => $shot) {
            if (! is_array($shot) || ! is_string($shot['id'] ?? null) || preg_match('/^[A-Za-z0-9_-]{1,40}$/', $shot['id']) !== 1 || ! is_string($shot['description'] ?? null) || trim($shot['description']) === '') {
                return "shot_list[{$i}] needs an id (letters, digits, - and _) and a description.";
            }
            if (isset($ids[$shot['id']])) {
                return "shot_list[{$i}] repeats the id {$shot['id']}.";
            }
            $ids[$shot['id']] = true;
        }
        foreach (['storyboard' => ['frame', 'description'], 'deliverables' => ['kind', 'format']] as $list => $keys) {
            $rows = $c[$list] ?? null;
            if (! is_array($rows) || ! array_is_list($rows) || ($list === 'deliverables' && $rows === []) || count($rows) > 60) {
                return "{$list} must be a list".($list === 'deliverables' ? ' with at least one entry.' : ' of at most 60 entries.');
            }
            foreach ($rows as $i => $row) {
                foreach ($keys as $key) {
                    if (! is_array($row) || ! isset($row[$key]) || (! is_string($row[$key]) && ! is_int($row[$key])) || trim((string) $row[$key]) === '') {
                        return "{$list}[{$i}] needs {$key}.";
                    }
                }
            }
        }
        if (! is_array($c['mood_board'] ?? null) || ! array_is_list($c['mood_board']) || count($c['mood_board']) > 30) {
            return 'mood_board must be a list of at most 30 references.';
        }
        foreach ($c['mood_board'] as $i => $ref) {
            if (! is_array($ref) || ! is_string($ref['note'] ?? null) || trim($ref['note']) === '') {
                return "mood_board[{$i}] needs a note.";
            }
        }
        if (! is_array($c['props'] ?? null) || ! array_is_list($c['props']) || array_filter($c['props'], fn ($p) => ! is_string($p)) !== []) {
            return 'props must be a list of texts.';
        }
        $schedule = $c['schedule'] ?? null;
        if (! is_array($schedule) || ! is_string($schedule['date'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $schedule['date']) !== 1) {
            return 'schedule.date must be a Y-m-d date.';
        }

        return null;
    }

    /**
     * @param  array<mixed>  $content
     * @return list<string>
     */
    public static function shotIds(array $content): array
    {
        return array_values(array_map(fn (array $s): string => (string) $s['id'], array_filter((array) ($content['shot_list'] ?? []), is_array(...))));
    }
}
