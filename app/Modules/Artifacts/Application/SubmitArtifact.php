<?php

declare(strict_types=1);

namespace App\Modules\Artifacts\Application;

use App\Modules\Artifacts\Domain\ArtifactRefused;
use App\Modules\Artifacts\Domain\ArtifactStatus;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * `approval_request` for role steps (docs/API-CONTRACTS.md section B, `POST /artifacts/{id}/submit`):
 * the step names the artifact it puts under its approval gate. It creates and decides nothing; the
 * gate's approval is opened when the step completes, and the submitted artifacts become its subject
 * (ArtifactApprovals). Repeating it changes nothing.
 */
final readonly class SubmitArtifact
{
    public function __construct(private WorkflowDefinitions $definitions) {}

    /**
     * @return array{artifact_id: string, status: string, submitted: true, gate_kind: string}
     *
     * @throws ArtifactRefused
     */
    public function handle(CapabilityClaims $claims, string $artifactId): array
    {
        if ($claims->stepId === null || $claims->clientId === null) {
            throw new ArtifactRefused('forbidden', 403, 'Role step tokens only; the Director uses POST /internal/v1/approvals/request.');
        }

        return DB::transaction(function () use ($claims, $artifactId): array {
            $step = RunStep::query()->lockForUpdate()->find($claims->stepId);
            $artifact = Artifact::query()->lockForUpdate()->find(strtolower($artifactId));
            if (! $artifact instanceof Artifact) {
                throw new ArtifactRefused('not_found', 404, 'Artifact not found.');
            }
            if ($artifact->step_id !== $claims->stepId) {
                throw new ArtifactRefused('scope', 403, 'Only the step that wrote an artifact can submit it.');
            }
            if (! $step instanceof RunStep || $step->stepStatus() !== StepStatus::Running) {
                throw new ArtifactRefused('step_not_running', 409, 'The step is not running.');
            }
            if ($artifact->artifactStatus() !== ArtifactStatus::Draft) {
                throw new ArtifactRefused('artifact_not_draft', 409, "This artifact is {$artifact->status}.");
            }
            $kind = $this->gateKind($step);
            if ($kind === null) {
                throw new ArtifactRefused('no_approval_gate', 409, 'This step has no approval gate; its artifacts stay drafts.');
            }
            if ($artifact->submitted_at === null) {
                $artifact->forceFill(['submitted_at' => CarbonImmutable::now()])->save();
            }

            return ['artifact_id' => $artifact->id, 'status' => ArtifactStatus::Draft->value, 'submitted' => true, 'gate_kind' => $kind];
        });
    }

    private function gateKind(RunStep $step): ?string
    {
        $run = WorkflowRun::query()->find($step->run_id);
        if (! $run instanceof WorkflowRun) {
            return null;
        }
        try {
            return $this->definitions->find($run->definition_key, $run->definition_version)->step($step->key)->approvalKind();
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
