<?php

declare(strict_types=1);

namespace App\Modules\Research\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One recorded `web_fetch` (docs/SCHEMA.md, ADR 0008): append-only evidence that a page on the web
 * domain policy was read at `fetched_at` with this content hash. Written only by RecordFetch.
 *
 * @property string $id
 * @property string $client_id
 * @property string $run_id
 * @property string $step_id
 * @property string $url
 * @property string $final_url
 * @property string $host
 * @property CarbonImmutable $fetched_at
 * @property int $http_status
 * @property string|null $content_type
 * @property string $content_hash
 * @property int $byte_length
 * @property bool $truncated
 * @property string $trust_tier
 * @property string|null $content_ref
 * @property string $idempotency_key
 * @property string $request_hash
 */
final class ResearchSource extends Model
{
    use BelongsToClient, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'research_sources';

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'fetched_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'http_status' => 'integer',
            'byte_length' => 'integer',
            'truncated' => 'boolean',
        ];
    }
}
