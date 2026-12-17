<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * What the platform measured for one concept artifact version (docs/SCHEMA.md `originality_checks`):
 * similarity scores against the client's approved concepts of the last window, or `not_available`
 * with the reason. Written only by CheckOriginality, never by a model.
 *
 * @property string $id
 * @property string $client_id
 * @property string $run_id
 * @property string $step_id
 * @property string $artifact_id
 * @property string $status
 * @property string|null $reason_code
 * @property string|null $reason
 * @property string|null $model
 * @property int $window_days
 * @property int $compared_against
 * @property string $flag_threshold
 * @property list<array<string, mixed>> $results
 * @property string $idempotency_key
 * @property string $request_hash
 * @property CarbonImmutable $created_at
 */
final class OriginalityCheck extends Model
{
    use BelongsToClient, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'originality_checks';

    protected $guarded = [];

    /**
     * The shape tools, cards and pages read.
     *
     * @return array<string, mixed>
     */
    public function toView(): array
    {
        return [
            'id' => $this->id,
            'artifact_id' => $this->artifact_id,
            'status' => $this->status,
            'reason_code' => $this->reason_code,
            'reason' => $this->reason,
            'model' => $this->model,
            'window_days' => $this->window_days,
            'compared_against' => $this->compared_against,
            'flag_threshold' => (float) $this->flag_threshold,
            'results' => $this->results,
            'checked_at' => $this->created_at->utc()->toIso8601ZuluString('microsecond'),
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'results' => 'array',
            'window_days' => 'integer',
            'compared_against' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
