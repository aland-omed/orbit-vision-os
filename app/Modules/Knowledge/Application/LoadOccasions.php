<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use App\Modules\Knowledge\Domain\InvalidOccasion;
use App\Modules\Knowledge\Domain\OccasionEntry;
use App\Modules\Knowledge\Infrastructure\Occasion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Loads the agency-wide occasion registry from database/occasions/registry.php (p1.roles_v0). Every
 * entry is validated before anything is written (OccasionEntry); an entry is keyed by tier and
 * name, so a re-verified entry updates its row. Safe to run twice. Runs under owner scope.
 */
final class LoadOccasions
{
    /** @return array{created: list<string>, updated: list<string>, unchanged: list<string>} */
    public function handle(?string $file = null): array
    {
        $file ??= database_path('occasions/registry.php');
        $data = is_file($file) ? require $file : null;
        if (! is_array($data) || ! array_is_list($data)) {
            throw InvalidOccasion::because(basename($file), 'the registry file must return a list');
        }
        $now = CarbonImmutable::now();
        $entries = [];
        foreach ($data as $i => $row) {
            if (! is_array($row)) {
                throw InvalidOccasion::because("entry {$i}", 'must be an array');
            }
            $entry = OccasionEntry::fromArray($row, $now);
            $id = "{$entry->tier}:{$entry->name}";
            if (isset($entries[$id])) {
                throw InvalidOccasion::because($entry->name, 'is listed twice in its tier');
            }
            $entries[$id] = $entry;
        }

        return DB::transaction(function () use ($entries): array {
            $report = ['created' => [], 'updated' => [], 'unchanged' => []];
            foreach ($entries as $id => $entry) {
                $values = [
                    'date_rule' => $entry->dateRule,
                    'requires_announcement' => $entry->requiresAnnouncement,
                    'source_url' => $entry->sourceUrl,
                    'checked_at' => $entry->checkedAt,
                    'verified_by' => $entry->verifiedBy,
                    'notes' => $entry->notes,
                ];
                $row = Occasion::query()->whereNull('client_id')->where('tier', $entry->tier)->where('name', $entry->name)->lockForUpdate()->first();
                if ($row === null) {
                    Occasion::query()->create(['client_id' => null, 'tier' => $entry->tier, 'name' => $entry->name] + $values);
                    $report['created'][] = $id;

                    continue;
                }
                $row->fill($values);
                if ($row->isDirty()) {
                    $row->save();
                    $report['updated'][] = $id;
                } else {
                    $report['unchanged'][] = $id;
                }
            }

            return $report;
        });
    }
}
