<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An image authorization's reserved estimate, held until the call is recorded, released or expires.
 *
 * @property string $id
 * @property string $step_id
 * @property string $idempotency_key
 * @property string $estimate_usd
 * @property string $status
 * @property CarbonImmutable $expires_at
 */
final class ImageReservation extends Model
{
    use BelongsToClient, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'image_reservations';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'settled_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
