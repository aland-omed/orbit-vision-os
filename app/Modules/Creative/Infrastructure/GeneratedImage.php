<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One Images API call with its provenance (append-only).
 *
 * @property string $id
 * @property string $step_id
 * @property string $request_hash
 * @property string|null $prompt_ref
 * @property string $usd_estimate
 * @property list<string> $asset_ids
 * @property list<string> $reference_asset_ids
 * @property array<string, mixed> $moderation
 */
final class GeneratedImage extends Model
{
    use BelongsToClient, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'generated_images';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['reference_asset_ids' => 'array', 'asset_ids' => 'array', 'moderation' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
