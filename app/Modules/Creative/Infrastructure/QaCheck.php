<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One deterministic check of one design spec version and composition basis (append-only).
 *
 * @property string $id
 * @property string $client_id
 * @property string $run_id
 * @property string $artifact_version_id
 * @property string $check_key
 * @property string $basis_hash
 * @property bool $passed
 * @property string $summary
 * @property array<string, mixed> $detail
 * @property CarbonImmutable $created_at
 */
final class QaCheck extends Model
{
    use BelongsToClient, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'qa_checks';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['passed' => 'boolean', 'detail' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
