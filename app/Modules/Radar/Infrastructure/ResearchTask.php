<?php

declare(strict_types=1);

namespace App\Modules\Radar\Infrastructure;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A human research task for a sector (15-minute structured capture). Sector level: it holds no
 * client data, so it has no client_id.
 *
 * @property string $id
 * @property string $sector
 * @property string $title
 * @property string $instructions
 * @property string|null $assignee_user_id
 * @property string $created_by
 * @property CarbonImmutable $due_at
 * @property string $iso_week
 * @property string $status
 * @property array<string, mixed>|null $capture
 * @property CarbonImmutable|null $captured_at
 */
final class ResearchTask extends Model
{
    use HasUuids;

    protected $table = 'research_tasks';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['capture' => 'array', 'due_at' => 'immutable_datetime', 'captured_at' => 'immutable_datetime', 'closed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return ['id' => $this->id, 'sector' => $this->sector, 'title' => $this->title, 'instructions' => $this->instructions, 'assignee_user_id' => $this->assignee_user_id,
            'due_at' => $this->due_at->utc()->toIso8601ZuluString(), 'status' => $this->status, 'capture' => $this->capture, 'iso_week' => $this->iso_week];
    }
}
