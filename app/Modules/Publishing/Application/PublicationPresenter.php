<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Application;

use App\Modules\Integrations\Application\ResolveMode;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Publishing\Infrastructure\Publication;

/** The one shape of a publication that the owner API and the agent tool both return (docs/API-CONTRACTS.md, "Phase 6"). */
final readonly class PublicationPresenter
{
    public function __construct(private ResolveMode $mode) {}

    /** @return array<string, mixed> */
    public function present(Publication $p, ?ConnectedAccount $account): array
    {
        $m = $account instanceof ConnectedAccount ? $this->mode->forAccount($account) : null;

        return [
            'id' => $p->id, 'artifact_id' => $p->artifact_id, 'platform' => $p->platform, 'format' => $p->format, 'status' => $p->status,
            'mode' => $p->mode ?? $m?->mode() ?? 'test', 'reason' => $p->mode_reason ?? $m?->reason,
            'scheduled_for' => $p->scheduled_for->toIso8601String(), 'published_at' => $p->published_at?->toIso8601String(),
            'external_post_id' => $p->external_post_id, 'approval_id' => $p->approval_id, 'policy_id' => $p->policy_id,
            'would_send' => $p->would_send, 'last_error' => $p->last_error,
        ];
    }
}
