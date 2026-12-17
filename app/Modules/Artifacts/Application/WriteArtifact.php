<?php

declare(strict_types=1);

namespace App\Modules\Artifacts\Application;

use App\Modules\Artifacts\Domain\ArtifactKinds;
use App\Modules\Artifacts\Domain\ArtifactRefused;
use App\Modules\Artifacts\Domain\ArtifactStatus;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Creative\Application\RegisterDesignSpec;
use App\Modules\Creative\Application\ValidateGraphicArtifact;
use App\Modules\Creative\Domain\DesignSpecRefused;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Production\Domain\ProductionBrief;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * `artifact_write` (docs/API-CONTRACTS.md section B, `POST /artifacts`): one new artifact version,
 * `draft`, written by a running role step under the token's client scope (RLS). Client, run, step
 * and role come from the token. A `parent_id` continues that artifact's lineage with the next
 * version; content never changes after the write.
 *
 * Idempotent: the key is namespaced by the step; the same key and body return the first artifact,
 * a different body is an IdempotencyConflict. `artifact.created` / `artifact.versioned` is
 * recorded last in the transaction.
 */
final readonly class WriteArtifact
{
    public const MAX_CONTENT_BYTES = 204_800;

    public function __construct(private RecordEvent $recordEvent, private RegisterDesignSpec $designSpecs, private ValidateGraphicArtifact $graphics) {}

    /**
     * @return array{status: int, artifact: Artifact}
     *
     * @throws ArtifactRefused
     * @throws IdempotencyConflict
     */
    public function handle(CapabilityClaims $claims, string $kind, string $title, stdClass $content, ?string $parentId, string $idempotencyKey): array
    {
        if ($claims->stepId === null || $claims->runId === null || $claims->clientId === null) {
            throw new ArtifactRefused('forbidden', 403, 'Artifacts are written by role steps only.');
        }
        if (! ArtifactKinds::allowed($claims->roleKey, $kind)) {
            throw new ArtifactRefused('forbidden', 403, "Role {$claims->roleKey} may not write {$kind} artifacts.");
        }
        $json = json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($json) > self::MAX_CONTENT_BYTES) {
            throw new ArtifactRefused('invalid_input', 422, 'content may be at most '.self::MAX_CONTENT_BYTES.' bytes of JSON.');
        }
        $contentHash = hash('sha256', $json);
        $parentId = $parentId === null ? null : strtolower($parentId);
        $key = hash('sha256', "step:{$claims->stepId}:{$idempotencyKey}");
        $requestHash = hash('sha256', (string) json_encode([$kind, $title, $contentHash, $parentId], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($claims, $kind, $title, $json, $contentHash, $parentId, $key, $requestHash): array {
            // The step row lock serializes this step's writes (replay and status checks).
            $step = RunStep::query()->lockForUpdate()->find($claims->stepId);
            $existing = Artifact::query()->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if (! hash_equals($existing->request_hash, $requestHash)) {
                    throw new IdempotencyConflict('This Idempotency-Key was used for a different artifact.');
                }

                return ['status' => 200, 'artifact' => $existing];
            }
            if (! $step instanceof RunStep || $step->stepStatus() !== StepStatus::Running) {
                throw new ArtifactRefused('step_not_running', 409, 'The step is not running.');
            }

            $lineage = (string) Str::uuid7();
            $version = 1;
            if ($parentId !== null) {
                // Visible under the token's client scope (RLS), or it does not exist for this step.
                $parent = Artifact::query()->find($parentId);
                if (! $parent instanceof Artifact) {
                    throw new ArtifactRefused('not_found', 404, 'Parent artifact not found.');
                }
                if ($parent->kind !== $kind) {
                    throw new ArtifactRefused('invalid_input', 422, 'A new version must keep its parent\'s kind.');
                }
                $lineage = $parent->lineage_id;
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ["artifact-lineage:{$lineage}"]);
                $version = (int) Artifact::query()->where('lineage_id', $lineage)->max('version') + 1;
            }

            $id = (string) Str::uuid7();
            DB::table('artifacts')->insert([
                'id' => $id,
                'client_id' => $step->client_id,
                'run_id' => $step->run_id,
                'step_id' => $step->id,
                'role_key' => $step->role_key,
                'kind' => $kind,
                'title' => $title,
                'status' => ArtifactStatus::Draft->value,
                'content' => $json,
                'content_hash' => $contentHash,
                'version' => $version,
                'lineage_id' => $lineage,
                'parent_id' => $parentId,
                'idempotency_key' => $key,
                'request_hash' => $requestHash,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $artifact = Artifact::query()->findOrFail($id);
            // A design spec is also a row (design_specs); a graphic or carousel names the specs it shows. Invalid content
            // refuses the whole write, so the model learns why and no unusable artifact exists.
            try {
                $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
                $decoded = is_array($decoded) ? $decoded : [];
                if ($kind === 'design_spec') {
                    $this->designSpecs->handle($step, $artifact, $decoded);
                } elseif ($kind === 'graphic' || $kind === 'carousel') {
                    $this->graphics->handle($step, $kind, $decoded);
                } elseif ($kind === 'production_brief') {
                    $problem = ProductionBrief::problem($decoded);
                    if ($problem !== null) {
                        throw new ArtifactRefused('invalid_input', 422, $problem);
                    }
                }
            } catch (DesignSpecRefused $e) {
                throw new ArtifactRefused($e->errorCode, $e->status, $e->getMessage());
            }

            $this->recordEvent->handle(new EventData(
                type: $version === 1 ? EventType::ArtifactCreated : EventType::ArtifactVersioned,
                actor: "role:{$step->role_key}",
                summary: mb_substr(($version === 1 ? 'Artifact created' : "Artifact version {$version}")." ({$kind}) by {$step->role_key}", 0, 200),
                source: EventSource::Laravel,
                payload: ['artifact_id' => $artifact->id, 'kind' => $kind, 'version' => $version, 'lineage_id' => $lineage],
                runId: $step->run_id,
                stepId: $step->id,
                roleKey: $step->role_key,
                clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
                id: EventIds::for("artifact:{$artifact->id}", 'written'),
            ));

            return ['status' => 201, 'artifact' => $artifact];
        });
    }
}
