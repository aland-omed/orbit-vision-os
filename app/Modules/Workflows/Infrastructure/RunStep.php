<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use App\Modules\Workflows\Domain\StepStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * `client_id` is copied from the run so RLS applies to steps directly (docs/SCHEMA.md).
 *
 * The aggregate guards its state machine: saving a status change that StepStatus does not allow
 * throws IllegalTransition (docs/PROTOCOLS.md section 9), whichever action makes the change.
 *
 * @property string $id
 * @property string $run_id
 * @property string|null $client_id
 * @property string $key
 * @property string $role_key
 * @property string $status
 * @property int $attempt
 * @property array<string, mixed>|null $output
 * @property string $cost_usd
 * @property string|null $max_budget_usd
 * @property string $image_budget_usd
 * @property CarbonImmutable|null $reservation_released_at
 * @property int $turns
 * @property string|null $session_id
 * @property CarbonImmutable|null $heartbeat_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property string|null $input_hash
 * @property string|null $context_pack_id
 * @property string $accounting_status
 * @property string|null $prompt_version
 * @property array<string, mixed>|null $error
 * @property int $start_count
 * @property int $start_attempts
 * @property string|null $awaiting_approval_kind
 * @property string|null $consultation_id
 * @property string|null $parallel_group
 */
#[Fillable(['run_id', 'client_id', 'key', 'role_key', 'status', 'attempt', 'input_hash', 'context_pack_id', 'output', 'cost_usd', 'max_budget_usd', 'image_budget_usd', 'reservation_released_at', 'turns', 'session_id', 'prompt_version', 'accounting_status', 'heartbeat_at', 'started_at', 'finished_at', 'error', 'start_count', 'start_attempts', 'awaiting_approval_kind', 'consultation_id', 'parallel_group'])]
final class RunStep extends Model
{
    use BelongsToClient, HasUuids;

    public function stepStatus(): StepStatus
    {
        return StepStatus::from($this->status);
    }

    /**
     * Running, but the agent's session id is not stored yet: the dispatcher owns it (start retries),
     * the office shows it as queued, recovery leaves it alone (docs/PROTOCOLS.md section 9).
     */
    public function isStarting(): bool
    {
        return $this->status === StepStatus::Running->value && $this->session_id === null && $this->start_count > 0;
    }

    /** The idempotency key of the current start (M4: a new start of the row gets a new key). */
    public function startKey(): string
    {
        return "step:{$this->id}:start:{$this->start_count}";
    }

    /**
     * Moves the step to `$to` with the given attributes, refusing transitions the state machine
     * does not allow.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function transitionTo(StepStatus $to, array $attributes = []): void
    {
        $this->stepStatus()->assertCanTransitionTo($to);
        $this->update(['status' => $to->value] + $attributes);
    }

    protected static function booted(): void
    {
        self::updating(function (RunStep $step): void {
            if ($step->isDirty('status')) {
                StepStatus::from((string) $step->getOriginal('status'))->assertCanTransitionTo(StepStatus::from($step->status));
            }
        });
    }

    /** @return BelongsTo<WorkflowRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'output' => 'array',
            'error' => 'array',
            'cost_usd' => 'decimal:6',
            'max_budget_usd' => 'decimal:6',
            'image_budget_usd' => 'decimal:6',
            'reservation_released_at' => 'immutable_datetime',
            'heartbeat_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'start_count' => 'integer',
            'start_attempts' => 'integer',
        ];
    }
}
