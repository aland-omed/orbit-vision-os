<?php

declare(strict_types=1);

namespace App\Modules\Radar\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The stored Monday digest of a client's top opportunities for an ISO week.
 *
 * @property string $id
 * @property string $client_id
 * @property string $iso_week
 * @property list<array<string, mixed>> $items
 * @property CarbonImmutable $created_at
 */
final class RadarDigest extends Model
{
    use BelongsToClient, HasUuids;

    public $timestamps = false;

    protected $table = 'radar_digests';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['items' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
