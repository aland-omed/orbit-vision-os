<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $schedule_key
 * @property CarbonImmutable $occurrence_at
 * @property string $status
 * @property string $idempotency_key
 */
final class ScheduleRun extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurrence_at' => 'immutable_datetime'];
    }
}
