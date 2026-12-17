<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Application;

use App\Modules\Approvals\Domain\ExternalApprovalEffect;
use App\Modules\Approvals\Infrastructure\ExternalApproval;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * Records a person's decision on an external-action approval once (publish, ad change, report) and
 * lets the subject's module react in the same transaction. Deciding again with the same decision
 * returns the stored row; the opposite decision is refused (`already_decided`).
 */
final readonly class DecideExternalApproval
{
    public function __construct(private DatabaseScope $scope, private Container $container) {}

    /** @throws Refusal */
    public function handle(string $approvalId, string $userId, bool $approve, ?string $note): ExternalApproval
    {
        return $this->scope->runAsOwner(fn (): ExternalApproval => DB::transaction(function () use ($approvalId, $userId, $approve, $note): ExternalApproval {
            $approval = ExternalApproval::query()->lockForUpdate()->find($approvalId);
            if (! $approval instanceof ExternalApproval) {
                throw new Refusal('not_found', 'Not found.', 404);
            }
            if ($approval->status !== 'pending') {
                if (($approval->status === 'approved') === $approve) {
                    return $approval;
                }
                throw new Refusal('already_decided', 'This approval was already decided the other way and never changes.', 409);
            }
            $approval->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $userId, 'decided_at' => CarbonImmutable::now(), 'note' => $note]);
            foreach ($this->container->tagged('external_approval_effects') as $effect) {
                if ($effect instanceof ExternalApprovalEffect && $effect->subjectType() === $approval->subject_type) {
                    $effect->decided($approval, $approve);
                }
            }

            return $approval;
        }));
    }
}
