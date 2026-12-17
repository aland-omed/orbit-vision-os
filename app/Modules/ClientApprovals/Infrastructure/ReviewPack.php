<?php

declare(strict_types=1);

namespace App\Modules\ClientApprovals\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `review_packs`: what the agency sends one client to approve.
 *
 * @property string $id
 * @property string $client_id
 * @property string $title
 * @property string $status
 * @property string $built_by
 */
final class ReviewPack extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'review_packs';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];
}
