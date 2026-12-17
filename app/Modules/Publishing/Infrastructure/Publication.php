<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Infrastructure;

use App\Modules\Integrations\Domain\Platform;
use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One piece of approved content headed for one platform account (docs/SCHEMA.md, p6).
 *
 * @property string $id
 * @property string $client_id
 * @property string $artifact_id
 * @property string|null $work_item_id
 * @property string $account_id
 * @property string $platform
 * @property string $format
 * @property string $caption
 * @property list<array{url: string, kind: string}> $media
 * @property CarbonImmutable $scheduled_for
 * @property string $status
 * @property string|null $approval_id
 * @property string|null $policy_id
 * @property string $idempotency_key
 * @property string|null $container_id
 * @property string|null $external_post_id
 * @property list<array<string, mixed>>|null $would_send
 * @property string|null $mode
 * @property string|null $mode_reason
 * @property string|null $last_error
 * @property int $attempts
 * @property CarbonImmutable|null $published_at
 */
final class Publication extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'publications';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function platformEnum(): Platform
    {
        return Platform::from($this->platform);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['media' => 'array', 'would_send' => 'array', 'scheduled_for' => 'immutable_datetime', 'published_at' => 'immutable_datetime', 'attempts' => 'integer'];
    }
}
