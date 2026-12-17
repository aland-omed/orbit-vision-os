<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use App\Modules\Workflows\Domain\RunStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The run aggregate. Saving a status change that RunStatus does not allow throws
 * IllegalTransition (docs/PROTOCOLS.md section 9).
 *
 * @property string $id
 * @property string|null $client_id
 * @property string $definition_key
 * @property int $definition_version
 * @property string $status
 * @property array<string, mixed> $trigger
 * @property string $budget_usd
 * @property string $cost_usd
 * @property string $idempotency_key
 * @property string|null $created_by
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property string|null $outcome how an approval-gated run ended: approved, rejected or null (p1.approval)
 */
#[Fillable(['client_id', 'definition_key', 'definition_version', 'status', 'trigger', 'budget_usd', 'cost_usd', 'idempotency_key', 'created_by', 'started_at', 'finished_at', 'outcome'])]
final class WorkflowRun extends Model
{
    use BelongsToClient, HasUuids;

    public function runStatus(): RunStatus
    {
        return RunStatus::from($this->status);
    }

    /** @param array<string, mixed> $attributes */
    public function transitionTo(RunStatus $to, array $attributes = []): void
    {
        $this->runStatus()->assertCanTransitionTo($to);
        $this->update(['status' => $to->value] + $attributes);
    }

    protected static function booted(): void
    {
        self::updating(function (WorkflowRun $run): void {
            if ($run->isDirty('status')) {
                RunStatus::from((string) $run->getOriginal('status'))->assertCanTransitionTo(RunStatus::from($run->status));
            }
        });
    }

    /** @return HasMany<RunStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(RunStep::class, 'run_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'trigger' => 'array',
            'budget_usd' => 'decimal:4',
            'cost_usd' => 'decimal:6',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
