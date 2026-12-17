<?php

declare(strict_types=1);

namespace App\Modules\Ads\Application;

use App\Modules\Ads\Infrastructure\AdChange;
use App\Modules\Approvals\Domain\ExternalApprovalEffect;
use App\Modules\Approvals\Infrastructure\ExternalApproval;

/** An approved ad change becomes `approved` (still not applied); a rejected one is `rejected`. */
final readonly class AdChangeDecision implements ExternalApprovalEffect
{
    public function subjectType(): string
    {
        return 'ad_change';
    }

    public function decided(ExternalApproval $approval, bool $approved): void
    {
        AdChange::query()->where('client_id', $approval->client_id)->whereKey($approval->subject_id)->where('status', 'proposed')
            ->update(['status' => $approved ? 'approved' : 'rejected', 'updated_at' => now()]);
    }
}
