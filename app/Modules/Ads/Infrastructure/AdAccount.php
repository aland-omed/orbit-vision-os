<?php

declare(strict_types=1);

namespace App\Modules\Ads\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An advertising account of a client, linked to its connected account.
 *
 * @property string $id
 * @property string $client_id
 * @property string $account_id
 * @property string $platform
 * @property string|null $external_id
 * @property string $name
 * @property string $currency
 * @property string $access_tier
 * @property bool $writes_enabled
 */
final class AdAccount extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'ad_accounts';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['writes_enabled' => 'boolean'];
    }
}
