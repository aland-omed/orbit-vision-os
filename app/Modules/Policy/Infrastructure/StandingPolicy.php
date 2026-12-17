<?php

declare(strict_types=1);

namespace App\Modules\Policy\Infrastructure;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A row of `policies` (docs/SCHEMA.md): the standing permission for an external action, with a
 * ceiling. Agency-wide rows (null client) are visible to every client scope.
 *
 * @property string $id
 * @property string|null $client_id
 * @property string $action
 * @property string $mode
 * @property array<string, mixed> $ceiling
 * @property bool $active
 * @property string $created_by
 */
final class StandingPolicy extends Model
{
    use HasUuids;

    protected $table = 'policies';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['ceiling' => 'array', 'active' => 'boolean'];
    }
}
