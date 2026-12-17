<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $step_id
 * @property string $run_id
 * @property string|null $client_id
 * @property string $reason_code
 * @property array<string, mixed> $detail
 * @property string|null $resolution
 * @property CarbonImmutable|null $resolved_at
 */
final class Blocker extends Model
{
    use BelongsToClient, HasUuids;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['detail' => 'array', 'resolved_at' => 'immutable_datetime'];
    }
}
