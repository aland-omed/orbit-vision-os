<?php

declare(strict_types=1);

namespace App\Modules\Evals\Domain;

use App\Modules\Workflows\Domain\StructuredOutputSchema;

/**
 * Deterministic scoring of one structured output (p7.evals). Pure, no model, no database.
 *
 * Gate: the output must satisfy the step's output schema, otherwise the score is 0. Then each
 * applicable check passes or fails and the score is the share that passed, 0 to 100:
 * - `text_filled`: no string value in the output is blank;
 * - `no_placeholders`: no string value holds TODO, TBD, lorem ipsum, XXX or an [insert ...] marker;
 * - `sources_present`: where the output has `sources`/`findings[].sources`, none is empty and every
 *   `fetched_at` that is given parses as a time (applicable only when the output has such a field).
 */
final class EvalScorer
{
    public const WEIGHT_DETERMINISTIC = 0.6;

    public const WEIGHT_JUDGMENT = 0.4;

    /**
     * @param  array<string, mixed>  $schema  the step's output schema (the `output` part of the envelope)
     * @return array{schema_valid: bool, schema_errors: array<string, list<string>>, checks: list<array{name: string, passed: bool, detail: string|null}>, score: float}
     */
    public static function score(mixed $output, array $schema): array
    {
        $decoded = json_decode((string) json_encode($output), false);
        $errors = StructuredOutputSchema::validate($decoded, $schema);
        if ($errors !== []) {
            return ['schema_valid' => false, 'schema_errors' => $errors, 'checks' => [], 'score' => 0.0];
        }
        $strings = [];
        $sourceLists = [];
        self::walk($output, '', $strings, $sourceLists);

        $checks = [];
        $blank = array_keys(array_filter($strings, fn (string $s): bool => trim($s) === ''));
        $checks[] = ['name' => 'text_filled', 'passed' => $blank === [], 'detail' => $blank === [] ? null : 'blank at '.implode(', ', array_slice($blank, 0, 5))];
        $placeholders = array_keys(array_filter($strings, fn (string $s): bool => preg_match('/\b(TODO|TBD|XXX)\b|lorem ipsum|\[insert[^\]]*\]/i', $s) === 1));
        $checks[] = ['name' => 'no_placeholders', 'passed' => $placeholders === [], 'detail' => $placeholders === [] ? null : 'placeholder at '.implode(', ', array_slice($placeholders, 0, 5))];
        if ($sourceLists !== []) {
            $bad = [];
            foreach ($sourceLists as $path => $list) {
                if ($list === []) {
                    $bad[] = $path.' is empty';

                    continue;
                }
                foreach ($list as $i => $source) {
                    if (is_array($source) && isset($source['fetched_at']) && (! is_string($source['fetched_at']) || strtotime($source['fetched_at']) === false)) {
                        $bad[] = "{$path}[{$i}].fetched_at is not a time";
                    }
                }
            }
            $checks[] = ['name' => 'sources_present', 'passed' => $bad === [], 'detail' => $bad === [] ? null : implode('; ', array_slice($bad, 0, 5))];
        }
        $passed = count(array_filter($checks, fn (array $c): bool => $c['passed']));

        return ['schema_valid' => true, 'schema_errors' => [], 'checks' => $checks, 'score' => round(100 * $passed / count($checks), 2)];
    }

    /**
     * Total score: the deterministic score alone without a judgment, else the 0.6 / 0.4 blend.
     * A schema-invalid output is always 0.
     */
    public static function total(float $deterministic, ?float $judgment, bool $schemaValid): float
    {
        if (! $schemaValid) {
            return 0.0;
        }

        return $judgment === null ? round($deterministic, 2) : round(self::WEIGHT_DETERMINISTIC * $deterministic + self::WEIGHT_JUDGMENT * $judgment, 2);
    }

    /**
     * @param  array<string, string>  $strings
     * @param  array<string, array<mixed>>  $sourceLists
     */
    private static function walk(mixed $value, string $path, array &$strings, array &$sourceLists): void
    {
        if (is_string($value)) {
            $strings[$path === '' ? '/' : $path] = $value;

            return;
        }
        if (! is_array($value)) {
            return;
        }
        foreach ($value as $key => $child) {
            $childPath = $path.'/'.$key;
            if ($key === 'sources' && is_array($child)) {
                $sourceLists[$childPath] = $child;
            }
            self::walk($child, $childPath, $strings, $sourceLists);
        }
    }
}
