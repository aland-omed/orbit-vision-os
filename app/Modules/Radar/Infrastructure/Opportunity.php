<?php

declare(strict_types=1);

namespace App\Modules\Radar\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A sourced opportunity for one client (docs/SCHEMA.md "Phase 7"). Never exists without evidence.
 *
 * @property string $id
 * @property string $client_id
 * @property string $kind
 * @property string|null $occasion_id
 * @property string|null $research_task_id
 * @property string|null $run_id
 * @property string $title
 * @property string $summary
 * @property list<array<string, mixed>> $evidence
 * @property array<string, mixed> $scores
 * @property array<string, mixed>|null $classification
 * @property string $total_score
 * @property string $status
 * @property int|null $lead_time_days
 * @property string $iso_week
 * @property string $dedupe_key
 * @property CarbonImmutable $created_at
 */
final class Opportunity extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'opportunities';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['evidence' => 'array', 'scores' => 'array', 'classification' => 'array', 'lead_time_days' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime'];
    }

    /**
     * Inserts unless the client already has this dedupe key (no exception, so an open Postgres
     * transaction is never poisoned). Returns true when a row was written.
     *
     * @param  array<string, mixed>  $row
     */
    public static function insertOnce(array $row): bool
    {
        $now = now()->utc()->format('Y-m-d H:i:s.u\\Z');
        foreach (['evidence', 'scores', 'classification'] as $json) {
            if (array_key_exists($json, $row) && $row[$json] !== null) {
                $row[$json] = json_encode($row[$json], JSON_THROW_ON_ERROR);
            }
        }

        return DB::table('opportunities')->insertOrIgnore($row + ['id' => (string) Str::uuid7(), 'created_at' => $now, 'updated_at' => $now]) === 1;
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return ['id' => $this->id, 'kind' => $this->kind, 'title' => $this->title, 'summary' => $this->summary, 'evidence' => $this->evidence, 'scores' => $this->scores,
            'total_score' => (float) $this->total_score, 'status' => $this->status, 'lead_time_days' => $this->lead_time_days, 'iso_week' => $this->iso_week,
            'occasion_id' => $this->occasion_id, 'classification' => $this->classification];
    }
}
