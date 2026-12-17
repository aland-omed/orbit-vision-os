<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $client_id
 * @property int $version
 * @property array<string, mixed> $colors
 * @property array<string, mixed> $typography
 * @property list<mixed> $restrictions
 * @property list<mixed> $disclaimers
 * @property list<string> $languages
 * @property list<string> $logo_asset_ids
 * @property string $tone
 * @property string $status
 */
final class BrandKit extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'brand_kits';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public $timestamps = false;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['colors' => 'array', 'typography' => 'array', 'restrictions' => 'array', 'disclaimers' => 'array', 'languages' => 'array', 'logo_asset_ids' => 'array', 'created_at' => 'immutable_datetime', 'approved_at' => 'immutable_datetime', 'rejected_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
