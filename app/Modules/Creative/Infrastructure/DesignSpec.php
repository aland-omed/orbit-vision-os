<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The validated projection of a design_spec artifact (append-only).
 *
 * @property string $id
 * @property string $client_id
 * @property string $run_id
 * @property string $step_id
 * @property string $artifact_id
 * @property string $template_id
 * @property string $template_version_id
 * @property string $template_key
 * @property string $template_commit
 * @property string $brief
 * @property list<string> $locales
 * @property list<array{w: int, h: int}> $sizes
 * @property array<string, array<string, string>> $slots
 * @property array<string, string>|null $colors
 * @property array<string, mixed>|null $layout
 * @property array{logo: string|null, product: string|null} $assets
 * @property array{candidate_asset_ids?: list<string>, chosen_asset_id?: string|null, notes?: string|null} $imagery
 * @property string|null $copy_ref
 * @property list<string> $fact_ids
 * @property CarbonImmutable $created_at
 */
final class DesignSpec extends Model
{
    use BelongsToClient, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'design_specs';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['locales' => 'array', 'sizes' => 'array', 'slots' => 'array', 'colors' => 'array', 'layout' => 'array', 'assets' => 'array', 'fact_ids' => 'array', 'imagery' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
