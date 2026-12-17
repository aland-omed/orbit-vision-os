<?php

declare(strict_types=1);

namespace App\Modules\Ads\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A proposed change to a campaign. Nothing reaches a platform until it is `approved`, passes the
 * ceiling again and the account is live for writes; otherwise it ends `test_recorded`.
 *
 * @property string $id
 * @property string $client_id
 * @property string $ad_account_id
 * @property string $campaign_id
 * @property string $kind
 * @property array<string, mixed> $proposed
 * @property string $reason
 * @property string $status
 * @property string|null $approval_id
 * @property string|null $rolls_back_id
 * @property list<array<string, mixed>>|null $apply_plan
 * @property array<string, mixed>|null $rollback
 * @property CarbonImmutable|null $applied_at
 * @property string|null $last_error
 * @property string $idempotency_key
 * @property string $proposed_by
 */
final class AdChange extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'ad_changes';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['proposed' => 'array', 'apply_plan' => 'array', 'rollback' => 'array', 'applied_at' => 'immutable_datetime'];
    }
}
