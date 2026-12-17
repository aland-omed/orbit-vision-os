<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A recorded handoff from a completed step to a step that depends on it (docs/PROTOCOLS.md section 5).
 *
 * @property string $id
 * @property string $run_id
 * @property string|null $client_id
 * @property string $from_step_id
 * @property string $to_step_id
 * @property string $summary
 * @property list<string> $artifact_ids
 */
#[Fillable(['run_id', 'client_id', 'from_step_id', 'to_step_id', 'summary', 'artifact_ids'])]
final class Handoff extends Model
{
    use BelongsToClient, HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['artifact_ids' => 'array'];
    }
}
