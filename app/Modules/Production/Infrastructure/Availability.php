<?php

declare(strict_types=1);

namespace App\Modules\Production\Infrastructure;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `availability`: hours one person can work on a date. Not client data.
 *
 * @property string $id
 * @property string $user_id
 * @property string $hours
 */
final class Availability extends Model
{
    use HasUuids;

    protected $table = 'availability';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function day(): string
    {
        return substr((string) $this->getRawOriginal('date'), 0, 10);
    }
}
