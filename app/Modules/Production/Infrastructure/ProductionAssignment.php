<?php

declare(strict_types=1);

namespace App\Modules\Production\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `production_assignments`. Client scoped; the assignee also reads their own rows (RLS).
 *
 * @property string $id
 * @property string $client_id
 * @property string $work_item_id
 * @property string $kind
 * @property string $assignee_user_id
 * @property string|null $source_assignment_id
 * @property string|null $brief_artifact_id
 * @property string $title
 * @property string $effort_hours
 * @property string $status
 * @property string|null $blocker_note
 * @property array<string, bool> $shot_progress
 * @property array<string, mixed> $workspace
 */
final class ProductionAssignment extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'production_assignments';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['shot_progress' => 'array', 'workspace' => 'array'];
    }

    public function scheduledOn(): string
    {
        return substr((string) $this->getRawOriginal('scheduled_on'), 0, 10);
    }

    public function dueOn(): ?string
    {
        $v = $this->getRawOriginal('due_on');

        return $v === null ? null : substr((string) $v, 0, 10);
    }

    public function proposedOn(): ?string
    {
        $v = $this->getRawOriginal('proposed_on');

        return $v === null ? null : substr((string) $v, 0, 10);
    }
}
