<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `work_item_dependencies`: `item_id` may not be dated before `depends_on_id`.
 *
 * @property string $item_id
 * @property string $depends_on_id
 */
final class WorkItemDependency extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'work_item_dependencies';

    public $timestamps = false;

    protected $guarded = [];
}
