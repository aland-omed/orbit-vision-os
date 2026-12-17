<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A render template (docs/SCHEMA.md). `client_id` null is an agency starter template.
 *
 * @property string $id
 * @property string|null $client_id
 * @property string $key
 * @property string $name
 * @property string $kind
 * @property array<string, mixed> $schema
 * @property array<string, mixed> $meta
 */
#[Fillable(['client_id', 'key', 'name', 'kind', 'schema', 'meta'])]
final class Template extends Model
{
    use BelongsToClient;
    use HasUuids;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public static function sharesAgencyRows(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['schema' => 'array', 'meta' => 'array'];
    }

    /** @return HasMany<TemplateVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(TemplateVersion::class)->orderByDesc('version');
    }
}
