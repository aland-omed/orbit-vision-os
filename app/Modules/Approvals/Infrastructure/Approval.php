<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Infrastructure;

use App\Modules\Approvals\Domain\ApprovalStatus;
use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An owed or decided approval (docs/PROTOCOLS.md section 7). Created `pending` by CompleteStep at
 * an `approval:<kind>` gate; decided once by DecideApproval (a trigger refuses later changes).
 * `client_id` and `run_id` are checked against the step by the shared trigger.
 *
 * @property string $id
 * @property string|null $client_id
 * @property string $run_id
 * @property string $step_id
 * @property string $step_key
 * @property string $subject_type
 * @property string $subject_id
 * @property string $kind
 * @property int $round
 * @property string $status
 * @property string|null $decision_note
 * @property string|null $reason_code
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_key
 * @property string|null $decision_hash
 * @property array<string, mixed>|null $decision_result
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['id', 'client_id', 'run_id', 'step_id', 'step_key', 'subject_type', 'subject_id', 'kind', 'round', 'status', 'decision_note', 'reason_code', 'decided_by', 'decided_at', 'decision_key', 'decision_hash', 'decision_result'])]
final class Approval extends Model
{
    use BelongsToClient, HasUuids;

    public const SUBJECT_STEP_OUTPUT = 'step_output';

    public function approvalStatus(): ApprovalStatus
    {
        return ApprovalStatus::from($this->status);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'decision_result' => 'array',
        ];
    }
}
