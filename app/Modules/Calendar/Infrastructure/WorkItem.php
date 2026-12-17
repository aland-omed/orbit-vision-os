<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `work_items` (docs/SCHEMA.md, p4.calendar). Client scoped. Dates are plain `Y-m-d` strings.
 *
 * @property string $id
 * @property string $client_id
 * @property string $kind
 * @property string $stage
 * @property string $title
 * @property string|null $contract_id
 * @property string|null $deliverable_id
 * @property string $status
 * @property string|null $notes
 */
final class WorkItem extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'work_items';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function scheduledOn(): ?string
    {
        $v = $this->getRawOriginal('scheduled_on');

        return $v === null ? null : substr((string) $v, 0, 10);
    }

    public function periodStart(): ?string
    {
        $v = $this->getRawOriginal('period_start');

        return $v === null ? null : substr((string) $v, 0, 10);
    }
}
