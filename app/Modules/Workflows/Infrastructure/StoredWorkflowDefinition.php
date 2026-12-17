<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A loaded workflow definition version (agency configuration, no client data, no RLS).
 *
 * @property string $id
 * @property string $key
 * @property int $version
 * @property string $name
 * @property array<string, mixed> $definition
 * @property string $checksum
 * @property bool $active
 */
#[Fillable(['key', 'version', 'name', 'definition', 'checksum', 'active'])]
final class StoredWorkflowDefinition extends Model
{
    use HasUuids;

    protected $table = 'workflow_definitions';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['definition' => 'array', 'active' => 'boolean', 'version' => 'integer'];
    }
}
