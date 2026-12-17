<?php

declare(strict_types=1);

namespace App\Modules\Roles\Infrastructure;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A stored system prompt version of a role (docs/AGENTS.md). Immutable: a database trigger refuses
 * every change except retiring an active version, and the runtime role cannot delete rows. Written
 * only by LoadRolePrompts.
 *
 * @property string $id
 * @property string $role_key
 * @property int $version
 * @property string $label
 * @property string $system_prompt
 * @property array<string, array<string, mixed>> $agents
 * @property list<string> $tools
 * @property string $checksum
 * @property string $status
 * @property CarbonImmutable $activated_at
 * @property CarbonImmutable|null $retired_at
 */
final class RolePromptVersion extends Model
{
    use HasUuids;

    public const ACTIVE = 'active';

    public const RETIRED = 'retired';

    protected $table = 'role_prompt_versions';

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'agents' => 'array',
            'tools' => 'array',
            'activated_at' => 'immutable_datetime',
            'retired_at' => 'immutable_datetime',
        ];
    }
}
