<?php

declare(strict_types=1);

namespace App\Modules\Production\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Row of `footage_assets`: one uploaded video and what ingestion measured. Metadata is ffprobe's, never inferred.
 *
 * @property string $id
 * @property string $client_id
 * @property string $assignment_id
 * @property string $storage_key
 * @property string $original_name
 * @property string $mime
 * @property int $byte_length
 * @property string $sha256
 * @property string $status
 * @property int|null $duration_ms
 * @property array<string, mixed> $metadata
 * @property list<array<string, mixed>> $scene_tags
 * @property string|null $thumbnail_key
 * @property string|null $ingest_error
 */
final class FootageAsset extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'footage_assets';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['metadata' => 'array', 'scene_tags' => 'array'];
    }

    /** @return array<string, mixed> */
    public function toView(): array
    {
        return [
            'id' => $this->id, 'assignment_id' => $this->assignment_id, 'original_name' => $this->original_name, 'mime' => $this->mime,
            'byte_length' => $this->byte_length, 'sha256' => $this->sha256, 'status' => $this->status, 'duration_ms' => $this->duration_ms,
            'metadata' => (object) $this->metadata, 'scene_tags' => $this->scene_tags, 'has_thumbnail' => $this->thumbnail_key !== null, 'ingest_error' => $this->ingest_error,
        ];
    }
}
