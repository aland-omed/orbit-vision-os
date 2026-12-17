<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One recorded question from one role's step to another role (docs/PROTOCOLS.md section 6).
 *
 * @property string $id
 * @property string $client_id
 * @property string $run_id
 * @property string $asking_step_id
 * @property string|null $consulted_step_id
 * @property string $from_role
 * @property string $to_role
 * @property string $question
 * @property list<array<string, mixed>> $context_refs
 * @property string|null $answer
 * @property array<string, mixed>|null $answer_detail
 * @property string $cost_usd
 * @property string $status
 * @property string $idempotency_key
 * @property string $request_hash
 * @property CarbonImmutable|null $answered_at
 * @property CarbonImmutable $created_at
 */
final class Consultation extends Model
{
    use BelongsToClient, HasUuids;

    public const REQUESTED = 'requested';

    public const ANSWERED = 'answered';

    public const FAILED = 'failed';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'context_refs' => 'array',
            'answer_detail' => 'array',
            'cost_usd' => 'decimal:6',
            'answered_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
