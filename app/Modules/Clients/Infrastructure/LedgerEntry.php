<?php

declare(strict_types=1);

namespace App\Modules\Clients\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `deliverable_ledger` (docs/SCHEMA.md, p2.clients). Client scoped; written only by the Clients actions.
 *
 * @property string $id
 * @property string $contract_id
 * @property string $deliverable_id
 * @property string $entry_type
 * @property string $reason
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 */
final class LedgerEntry extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'deliverable_ledger';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public $timestamps = false;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['quantity' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
