<?php

declare(strict_types=1);

namespace App\Modules\Artifacts\Infrastructure;

use App\Modules\Artifacts\Domain\ArtifactStatus;
use App\Modules\Shared\Infrastructure\Eloquent\BelongsToClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One artifact version (docs/SCHEMA.md, artifacts v0). Content and identity never change (trigger
 * `orbit_artifacts_guard`); only the status moves with the step's approval. Written by WriteArtifact.
 *
 * @property string $id
 * @property string $client_id
 * @property string $run_id
 * @property string $step_id
 * @property string $role_key
 * @property string $kind
 * @property string $title
 * @property string $status
 * @property array<string, mixed> $content
 * @property string $content_hash
 * @property int $version
 * @property string $lineage_id
 * @property string|null $parent_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $approval_id
 * @property CarbonImmutable|null $decided_at
 * @property string $idempotency_key
 * @property string $request_hash
 * @property CarbonImmutable|null $created_at
 */
final class Artifact extends Model
{
    use BelongsToClient, HasUuids;

    protected $table = 'artifacts';

    /** @var list<string> */
    protected $guarded = ['*'];

    public function artifactStatus(): ArtifactStatus
    {
        return ArtifactStatus::from($this->status);
    }

    /**
     * The tool shape (docs/API-CONTRACTS.md section B); content only when asked for.
     *
     * @return array<string, mixed>
     */
    public function toTool(bool $withContent): array
    {
        $iso = fn (?CarbonImmutable $t): ?string => $t?->utc()->toIso8601ZuluString('microsecond');
        $out = [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'run_id' => $this->run_id,
            'step_id' => $this->step_id,
            'role_key' => $this->role_key,
            'kind' => $this->kind,
            'title' => $this->title,
            'status' => $this->status,
            'version' => $this->version,
            'lineage_id' => $this->lineage_id,
            'parent_id' => $this->parent_id,
            'content_hash' => $this->content_hash,
            'submitted_at' => $iso($this->submitted_at),
            'approval_id' => $this->approval_id,
            'decided_at' => $iso($this->decided_at),
            'created_at' => $iso($this->created_at),
        ];
        if ($withContent) {
            // Decoded from the stored JSON with objects, so `{}` stays an object.
            $out['content'] = json_decode((string) $this->getRawOriginal('content'), false, 512, JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'content' => 'array',
            'version' => 'integer',
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
