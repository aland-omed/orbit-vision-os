<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One render call for one locale (append-only); failures are rows too.
 *
 * @property string $id
 * @property string $client_id
 * @property string $run_id
 * @property string $step_id
 * @property string $design_spec_id
 * @property string $mode
 * @property string $locale
 * @property string $status
 * @property string $template_commit
 * @property list<array{size: string, asset_id: string, width_px: int, height_px: int, sha256: string}> $outputs
 * @property list<array{param: string, text: string}> $a11y_text
 * @property list<string> $warnings
 * @property list<array{key: string, asset_id: string, sha256: string}> $assets_bound
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int $duration_ms
 * @property string $request_hash
 * @property CarbonImmutable $created_at
 */
final class RenderJob extends Model
{
    use BelongsToClient, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'render_jobs';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['outputs' => 'array', 'a11y_text' => 'array', 'warnings' => 'array', 'assets_bound' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
