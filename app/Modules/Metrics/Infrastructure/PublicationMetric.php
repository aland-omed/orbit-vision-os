<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One captured insights window of a publication. `source` says whether it is a live read or a
 * recorded fixture; the two are never mixed in a baseline.
 *
 * @property string $id
 * @property string $client_id
 * @property string $publication_id
 * @property string $window
 * @property CarbonImmutable $captured_at
 * @property array<string, float|int> $metrics
 * @property string $source
 */
final class PublicationMetric extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'publication_metrics';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['metrics' => 'array', 'captured_at' => 'immutable_datetime'];
    }
}
