<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The approval row an external action (publish, ad change, report) needs (docs/PRINCIPLES.md rule 4).
 * Unlike `approvals` it belongs to no workflow run step. Decided once (a trigger refuses later changes).
 *
 * @property string $id
 * @property string $client_id
 * @property string $kind
 * @property string $subject_type
 * @property string $subject_id
 * @property string $status
 * @property array<string, mixed>|null $ceiling
 * @property string|null $requested_by
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $note
 */
final class ExternalApproval extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'external_approvals';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['ceiling' => 'array', 'decided_at' => 'immutable_datetime'];
    }
}
