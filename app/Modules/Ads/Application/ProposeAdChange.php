<?php

declare(strict_types=1);

namespace App\Modules\Ads\Application;

use App\Modules\Ads\Domain\AdMoney;
use App\Modules\Ads\Infrastructure\AdAccount;
use App\Modules\Ads\Infrastructure\AdCampaign;
use App\Modules\Ads\Infrastructure\AdChange;
use App\Modules\Approvals\Infrastructure\ExternalApproval;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Records a proposed change and the approval row it needs. A budget increase above the authorized
 * ceiling is refused here, in code, before any row exists; it is checked again at apply time.
 */
final readonly class ProposeAdChange
{
    public function __construct(private DatabaseScope $scope, private AdCeilings $ceilings, private AdEvents $events) {}

    /** @throws Refusal */
    public function handle(string $clientId, string $actor, string $campaignId, string $kind, ?string $toDailyBudget, string $reason, string $idempotencyKey, ?string $rollsBackId = null, ?string $runId = null, ?string $stepId = null): AdChange
    {
        return $this->scope->runAsOwner(fn (): AdChange => DB::transaction(function () use ($clientId, $actor, $campaignId, $kind, $toDailyBudget, $reason, $idempotencyKey, $rollsBackId, $runId, $stepId): AdChange {
            $key = hash('sha256', "{$clientId}:{$idempotencyKey}");
            $existing = AdChange::query()->where('idempotency_key', $key)->first();
            if ($existing instanceof AdChange) {
                return $existing;
            }
            $campaign = AdCampaign::query()->where('client_id', $clientId)->find($campaignId);
            $account = $campaign instanceof AdCampaign ? AdAccount::query()->find($campaign->ad_account_id) : null;
            if (! $campaign instanceof AdCampaign || ! $account instanceof AdAccount) {
                throw new Refusal('not_found', 'That campaign does not exist for this client.', 404);
            }
            $proposed = ['kind' => $kind, 'currency' => $account->currency, 'from_daily_budget' => $campaign->daily_budget, 'from_status' => $campaign->status];
            if ($kind === 'budget_change') {
                try {
                    $to = AdMoney::format(AdMoney::cents((string) $toDailyBudget));
                } catch (InvalidArgumentException) {
                    throw new Refusal('invalid_budget', 'Give the new daily budget as an amount such as 25.00.', 422);
                }
                if (AdMoney::cents($to) === AdMoney::cents($campaign->daily_budget)) {
                    throw new Refusal('no_change', 'That is already the daily budget.', 422);
                }
                $proposed['to_daily_budget'] = $to;
            } elseif ($kind === 'pause' || $kind === 'resume') {
                $isPaused = $campaign->status === 'paused';
                if (($kind === 'pause') === $isPaused) {
                    throw new Refusal('no_change', $kind === 'pause' ? 'The campaign is already paused.' : 'The campaign is not paused.', 422);
                }
                $proposed['to_status'] = $kind === 'pause' ? 'paused' : 'active';
            } else {
                throw new Refusal('invalid_kind', 'Unknown change kind.', 422);
            }
            $this->ceilings->assertWithin($account, $campaign, $kind, $proposed['to_daily_budget'] ?? null);

            $id = (string) Str::uuid7();
            $approvalId = (string) Str::uuid7();
            ExternalApproval::query()->create([
                'id' => $approvalId, 'client_id' => $clientId, 'kind' => 'ad_change', 'subject_type' => 'ad_change', 'subject_id' => $id, 'status' => 'pending',
                'ceiling' => ['currency' => $account->currency, 'from_daily_budget' => $campaign->daily_budget, 'to_daily_budget' => $proposed['to_daily_budget'] ?? null],
                'requested_by' => str_starts_with($actor, 'user:') ? substr($actor, 5) : null,
            ]);
            $change = AdChange::query()->create([
                'id' => $id, 'client_id' => $clientId, 'ad_account_id' => $account->id, 'campaign_id' => $campaign->id, 'kind' => $kind, 'proposed' => $proposed,
                'reason' => mb_substr($reason, 0, 2000), 'status' => 'proposed', 'approval_id' => $approvalId, 'rolls_back_id' => $rollsBackId, 'idempotency_key' => $key, 'proposed_by' => $actor, 'run_id' => $runId, 'step_id' => $stepId,
            ]);
            $this->events->record($change, EventType::AdsChangeProposed, "Ad change proposed for {$campaign->name}", $actor, ['approval_id' => $approvalId]);

            return $change;
        }));
    }
}
