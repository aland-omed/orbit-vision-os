<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One tested commit of a template. `fixture_status` is `pass` only when every fixture passed.
 *
 * @property string $id
 * @property string $template_id
 * @property string|null $client_id
 * @property int $version
 * @property string $commit_sha
 * @property string $source seed|codex
 * @property string $fixture_status pending|pass|fail|error
 * @property int $fixtures_passed
 * @property int $fixtures_total
 * @property array<string, mixed>|null $fixture_report
 * @property CarbonImmutable|null $fixture_ran_at
 * @property CarbonImmutable|null $merged_at
 */
#[Fillable(['template_id', 'client_id', 'version', 'commit_sha', 'source', 'fixture_status', 'fixtures_passed', 'fixtures_total', 'fixture_report', 'fixture_ran_at', 'merged_by', 'merged_at', 'created_at', 'task_id'])]
final class TemplateVersion extends Model
{
    use BelongsToClient;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public static function sharesAgencyRows(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['fixture_report' => 'array', 'fixture_ran_at' => 'immutable_datetime', 'merged_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Template, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    /** Where the PNG of one fixture result is stored on the local disk. */
    public static function imagePath(string $key, string $commit, string $locale, string $size): string
    {
        return "orbit/templates/{$key}/{$commit}/{$locale}-{$size}.png";
    }
}
