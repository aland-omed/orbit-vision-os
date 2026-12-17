<?php

declare(strict_types=1);

namespace App\Modules\Ads\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The last read of one campaign. `source` is `live` or `recorded_fixture`.
 *
 * @property string $id
 * @property string $client_id
 * @property string $ad_account_id
 * @property string $external_id
 * @property string $name
 * @property string $status
 * @property string $daily_budget
 * @property array<string, int|float> $metrics
 * @property string $source
 * @property CarbonImmutable $snapshot_at
 */
final class AdCampaign extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'ad_campaigns';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['metrics' => 'array', 'snapshot_at' => 'immutable_datetime'];
    }
}
