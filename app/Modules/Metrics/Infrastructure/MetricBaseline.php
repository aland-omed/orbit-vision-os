<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Baseline of a metric per client, platform, format, window and source, computed in code.
 *
 * @property string $id
 * @property string $client_id
 * @property string $platform
 * @property string $format
 * @property string $metric
 * @property string $window
 * @property int $sample_size
 * @property string $source
 * @property string $mean
 * @property string $stddev
 * @property CarbonImmutable $computed_at
 */
final class MetricBaseline extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'metric_baselines';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sample_size' => 'integer', 'computed_at' => 'immutable_datetime'];
    }
}
