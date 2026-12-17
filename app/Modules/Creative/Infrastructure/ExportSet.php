<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The downloadable export set of an approved graphic for one platform spec (append-only).
 *
 * @property string $id
 * @property string $client_id
 * @property string $run_id
 * @property string $artifact_id
 * @property string $platform_spec
 * @property list<array<string, mixed>> $items
 * @property list<array<string, mixed>> $missing
 * @property CarbonImmutable $created_at
 */
final class ExportSet extends Model
{
    use BelongsToClient, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'export_sets';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['items' => 'array', 'missing' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
