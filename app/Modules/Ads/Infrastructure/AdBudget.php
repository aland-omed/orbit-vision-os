<?php

declare(strict_types=1);

namespace App\Modules\Ads\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The authorized daily ceiling for an ad account (or one campaign of it).
 *
 * @property string $id
 * @property string $client_id
 * @property string $ad_account_id
 * @property string|null $campaign_id
 * @property string $ceiling_amount
 * @property string $currency
 * @property string $set_by
 */
final class AdBudget extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'ad_budgets';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];
}
