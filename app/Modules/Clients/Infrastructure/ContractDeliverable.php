<?php

declare(strict_types=1);

namespace App\Modules\Clients\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Row of `contract_deliverables` (docs/SCHEMA.md, p2.clients). Client scoped; written only by the Clients actions. */
final class ContractDeliverable extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'contract_deliverables';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public $timestamps = true;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['quantity_per_period' => 'integer'];
    }
}
