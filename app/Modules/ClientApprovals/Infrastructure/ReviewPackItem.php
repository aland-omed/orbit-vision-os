<?php

declare(strict_types=1);

namespace App\Modules\ClientApprovals\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `review_pack_items`: one artifact version in a pack and the client's decision on it (immutable once made).
 *
 * @property string $id
 * @property string $client_id
 * @property string $pack_id
 * @property string $artifact_id
 * @property int $artifact_version
 * @property string $status
 * @property string|null $reason_code
 * @property string|null $note
 * @property string|null $decided_by
 */
final class ReviewPackItem extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'review_pack_items';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];
}
