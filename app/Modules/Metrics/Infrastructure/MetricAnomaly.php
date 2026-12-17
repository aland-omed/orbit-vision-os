<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A flagged deviation of one post from its baseline.
 *
 * @property string $id
 * @property string $client_id
 * @property string $publication_id
 * @property string $metric
 * @property string $window
 * @property string $value
 * @property string $baseline_mean
 * @property string $baseline_stddev
 * @property string $z_score
 * @property string $direction
 * @property int $sample_size
 * @property string $source
 * @property CarbonImmutable $flagged_at
 */
final class MetricAnomaly extends Model
{
    use BelongsToClient, HasUuids;

    public $timestamps = false;

    protected $table = 'metric_anomalies';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sample_size' => 'integer', 'flagged_at' => 'immutable_datetime'];
    }
}
