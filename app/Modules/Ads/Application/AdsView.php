<?php

declare(strict_types=1);

namespace App\Modules\Ads\Application;

use App\Modules\Ads\Domain\AdAnomalies;
use App\Modules\Ads\Infrastructure\AdAccount;
use App\Modules\Ads\Infrastructure\AdBudget;
use App\Modules\Ads\Infrastructure\AdCampaign;
use App\Modules\Ads\Infrastructure\AdChange;

/** The Ads page read: accounts, campaigns with their source, ceilings, anomalies and the change history. */
final readonly class AdsView
{
    /** @return array<string, mixed> */
    public function handle(string $clientId): array
    {
        $campaigns = AdCampaign::query()->where('client_id', $clientId)->orderBy('name')->get();
        $list = $campaigns->map(fn (AdCampaign $c): array => ['id' => $c->id, 'ad_account_id' => $c->ad_account_id, 'external_id' => $c->external_id, 'name' => $c->name, 'status' => $c->status,
            'daily_budget' => $c->daily_budget, 'metrics' => $c->metrics, 'source' => $c->source, 'snapshot_at' => $c->snapshot_at->toIso8601String()]);

        return [
            'accounts' => AdAccount::query()->where('client_id', $clientId)->orderBy('name')->get()->map(fn (AdAccount $a): array => ['id' => $a->id, 'platform' => $a->platform, 'name' => $a->name,
                'external_id' => $a->external_id, 'currency' => $a->currency, 'access_tier' => $a->access_tier, 'writes_enabled' => $a->writes_enabled, 'connected_account_id' => $a->account_id])->all(),
            'campaigns' => $list->all(),
            'budgets' => AdBudget::query()->where('client_id', $clientId)->get()->map(fn (AdBudget $b): array => ['ad_account_id' => $b->ad_account_id, 'campaign_id' => $b->campaign_id,
                'ceiling_amount' => $b->ceiling_amount, 'currency' => $b->currency])->all(),
            'anomalies' => AdAnomalies::flags($campaigns->map(fn (AdCampaign $c): array => ['id' => $c->id, 'name' => $c->name, 'status' => $c->status, 'metrics' => $c->metrics])->values()->all()),
            'changes' => AdChange::query()->where('client_id', $clientId)->orderByDesc('created_at')->limit(100)->get()->map(fn (AdChange $c): array => [
                'id' => $c->id, 'campaign_id' => $c->campaign_id, 'kind' => $c->kind, 'proposed' => $c->proposed, 'reason' => $c->reason, 'status' => $c->status, 'approval_id' => $c->approval_id,
                'rolls_back_id' => $c->rolls_back_id, 'applied_at' => $c->applied_at?->toIso8601String(), 'rollback' => $c->rollback, 'apply_plan' => $c->apply_plan, 'last_error' => $c->last_error,
                'mode' => in_array($c->status, ['test_recorded'], true) ? 'test' : ($c->status === 'applied' ? 'live' : null),
            ])->all(),
            'notice' => $campaigns->contains(fn (AdCampaign $c): bool => $c->source === 'recorded_fixture') ? 'Some campaigns are recorded sample data, not a live read.' : null,
        ];
    }
}
