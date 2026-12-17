<?php

declare(strict_types=1);

namespace App\Modules\Roles\Infrastructure;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A runtime role (docs/AGENTS.md, "Roles"): agency configuration, no client data, no RLS. Loaded
 * from database/roles/roles.php by LoadRolePrompts.
 *
 * @property string $key
 * @property string $name
 * @property string $department
 * @property string $kind
 * @property string|null $default_model
 * @property string|null $default_effort
 */
#[Fillable(['key', 'name', 'department', 'kind', 'default_model', 'default_effort'])]
final class Role extends Model
{
    protected $table = 'roles';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;
}
