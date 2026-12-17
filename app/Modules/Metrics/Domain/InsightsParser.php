<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Domain;

/** Reads a Graph API insights response (`data[].name`, `data[].values[0].value`) into numeric metrics. */
final class InsightsParser
{
    /**
     * @param  array<string, mixed>  $response
     * @return array<string, float>
     */
    public static function parse(array $response): array
    {
        $out = [];
        $data = $response['data'] ?? [];
        if (! is_array($data)) {
            return [];
        }
        foreach ($data as $row) {
            if (! is_array($row) || ! is_string($row['name'] ?? null)) {
                continue;
            }
            $value = $row['values'][0]['value'] ?? $row['total_value']['value'] ?? null;
            if (is_int($value) || is_float($value)) {
                $out[$row['name']] = (float) $value;
            }
        }

        return $out;
    }
}
