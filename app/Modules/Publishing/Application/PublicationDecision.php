<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Application;

use App\Modules\Approvals\Domain\ExternalApprovalEffect;
use App\Modules\Approvals\Infrastructure\ExternalApproval;
use App\Modules\Publishing\Infrastructure\Publication;

/** An approved publication becomes `scheduled`; a rejected one is `cancelled`. */
final readonly class PublicationDecision implements ExternalApprovalEffect
{
    public function subjectType(): string
    {
        return 'publication';
    }

    public function decided(ExternalApproval $approval, bool $approved): void
    {
        Publication::query()->where('client_id', $approval->client_id)->whereKey($approval->subject_id)->where('status', 'pending_approval')
            ->update(['status' => $approved ? 'scheduled' : 'cancelled', 'updated_at' => now()]);
    }
}
