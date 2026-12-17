<?php

declare(strict_types=1);

namespace App\Modules\Costs\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One billed AI operation. `usd_estimate` is the provider or SDK estimate; `usd_reconciled` is
 * filled by the weekly reconciliation against usage reports.
 *
 * @property string $id
 * @property string $provider
 * @property string|null $model
 * @property string $operation
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cache_read_tokens
 * @property int $cache_write_tokens
 * @property int $images
 * @property string $usd_estimate
 * @property string|null $usd_reconciled
 * @property string|null $run_id
 * @property string|null $step_id
 * @property string|null $client_id
 * @property string $idempotency_key
 * @property CarbonImmutable $occurred_at
 */
final class CostLedgerEntry extends Model
{
    use BelongsToClient, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'cost_ledger';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime', 'usd_estimate' => 'decimal:6', 'usd_reconciled' => 'decimal:6'];
    }
}
