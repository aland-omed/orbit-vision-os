<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Application;

use App\Modules\Approvals\Infrastructure\ExternalApproval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Policy\Infrastructure\StandingPolicy;
use App\Modules\Publishing\Infrastructure\Publication;

/**
 * The publish gate (docs/PRINCIPLES.md rules 3 and 4), enforced in code right before an adapter would be
 * reached: emergency stop first, then an `approved` approval row for this publication, or an
 * active standing policy whose ceiling still has room. The result names why a post may not go out.
 */
final readonly class PublishGate
{
    public function __construct(private EmergencyStop $stop, private StandingPolicies $policies) {}

    /** @return null|'paused'|'artifact_not_approved'|'requires_approval'|'ceiling' null means the post may go out */
    public function blockedReason(Publication $publication): ?string
    {
        if ($this->stop->activeFor($publication->client_id) !== null) {
            return 'paused';
        }
        // Review M10: the approval of the post is not enough; the artifact version it carries must still be approved.
        $artifact = Artifact::query()->where('client_id', $publication->client_id)->find($publication->artifact_id);
        if (! $artifact instanceof Artifact || $artifact->status !== 'approved') {
            return 'artifact_not_approved';
        }
        if ($publication->approval_id !== null) {
            $approval = ExternalApproval::query()->find($publication->approval_id);
            if ($approval instanceof ExternalApproval && $approval->isApproved() && $approval->kind === 'publish'
                && $approval->subject_type === 'publication' && $approval->subject_id === $publication->id && $approval->client_id === $publication->client_id) {
                return null;
            }
        }
        if ($publication->policy_id !== null) {
            $policy = StandingPolicy::query()->find($publication->policy_id);
            if ($policy instanceof StandingPolicy) {
                return $this->policies->allowsNow($policy, $publication) ? null : 'ceiling';
            }
        }

        return 'requires_approval';
    }
}
