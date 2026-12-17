<?php

declare(strict_types=1);

namespace App\Modules\Clients\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `contracts` (docs/SCHEMA.md, p2.clients). Client scoped; written only by the Clients actions.
 *
 * @property string $id
 * @property string $client_id
 * @property string $title
 * @property string $period_unit
 * @property string $status
 * @property string|null $notes
 * @property CarbonInterface|null $updated_at
 */
final class Contract extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'contracts';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public $timestamps = true;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['value_minor' => 'integer'];
    }
}
