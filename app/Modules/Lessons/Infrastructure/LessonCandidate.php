<?php

declare(strict_types=1);

namespace App\Modules\Lessons\Infrastructure;

use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A proposed lesson with its evidence and confidence (W13). It is not knowledge: only an accepted
 * candidate produces an approved `lessons` row, and only approved lessons reach context packs.
 *
 * @property string $id
 * @property string $client_id
 * @property string $title
 * @property string $body
 * @property string $kind
 * @property string $origin
 * @property list<array<string, mixed>> $evidence
 * @property string $confidence
 * @property string $status
 * @property string $dedupe_key
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $lesson_id
 */
final class LessonCandidate extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'lesson_candidates';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['evidence' => 'array', 'decided_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'body' => $this->body, 'kind' => $this->kind, 'origin' => $this->origin, 'evidence' => $this->evidence,
            'confidence' => (float) $this->confidence, 'status' => $this->status, 'decided_by' => $this->decided_by,
            'decided_at' => $this->decided_at?->utc()->toIso8601ZuluString(), 'lesson_id' => $this->lesson_id];
    }
}
