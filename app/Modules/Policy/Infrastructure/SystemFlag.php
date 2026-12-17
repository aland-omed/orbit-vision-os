<?php

declare(strict_types=1);

namespace App\Modules\Policy\Infrastructure;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Agency-wide switches such as `ai_paused`. Not client data, so no RLS.
 *
 * @property string $key
 * @property array<string, mixed> $value
 * @property string|null $updated_by
 */
#[Fillable(['key', 'value', 'updated_by'])]
final class SystemFlag extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['value' => 'array'];
    }
}
