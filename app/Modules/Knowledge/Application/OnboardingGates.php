<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use App\Modules\Approvals\Domain\ApprovalRefused;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Knowledge\Infrastructure\BrandKit;
use App\Modules\Knowledge\Infrastructure\ClientFact;

/**
 * Code behind the onboarding gates (p2.onboarding, rule 3): approving the `facts` gate of a run needs
 * every fact the run proposed to be decided (approved or rejected) by a person first, and approving
 * the `brand_kit` gate needs the brand kit the run proposed to be approved. Rejecting or asking for
 * a revision is never blocked. Runs under owner scope inside DecideApproval's transaction.
 */
final class OnboardingGates
{
    /** @throws ApprovalRefused */
    public function assertCanApprove(Approval $approval): void
    {
        if ($approval->kind === 'facts') {
            $open = ClientFact::query()->where('proposed_run_id', $approval->run_id)->where('status', 'suspected')->count();
            if ($open > 0) {
                throw new ApprovalRefused('proposals_undecided', 409, "{$open} proposed fact".($open === 1 ? ' is' : 's are').' not decided yet; approve or reject each one first.');
            }
        }
        if ($approval->kind === 'brand_kit') {
            $latest = BrandKit::query()->where('proposed_run_id', $approval->run_id)->orderByDesc('version')->first();
            if ($latest === null) {
                throw new ApprovalRefused('no_brand_kit', 409, 'This run proposed no brand kit; reject or ask for a revision instead.');
            }
            if ($latest->getAttribute('status') !== 'approved') {
                throw new ApprovalRefused('proposals_undecided', 409, 'The proposed brand kit is '.$latest->getAttribute('status').'; approve it first.');
            }
        }
    }
}
