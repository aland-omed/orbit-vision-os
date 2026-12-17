<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A single-use OAuth `state`; only its hash is stored.
 *
 * @property string $id
 * @property string $client_id
 * @property string $platform
 * @property string $user_id
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 */
final class OAuthState extends Model
{
    use BelongsToClient, HasUuids;

    public $timestamps = false;

    protected $table = 'oauth_states';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'used_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
