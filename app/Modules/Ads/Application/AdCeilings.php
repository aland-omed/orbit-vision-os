<?php

declare(strict_types=1);

namespace App\Modules\Ads\Application;

use App\Modules\Ads\Domain\AdMoney;
use App\Modules\Ads\Infrastructure\AdAccount;
use App\Modules\Ads\Infrastructure\AdBudget;
use App\Modules\Ads\Infrastructure\AdCampaign;
use App\Modules\Policy\Infrastructure\StandingPolicy;
use App\Modules\Shared\Domain\Refusal;

/**
 * Where spend stops, in code (docs/PRINCIPLES.md rule 4). A change that does not raise spend (a lower budget,
 * a pause) needs only an approval. A change that raises spend (a higher budget, a resume) also needs
 * an active standing `ad_change` policy and an authorized ceiling, and may not pass the lower of the
 * two. Checked when the change is proposed and again when it is applied.
 */
final readonly class AdCeilings
{
    /** @throws Refusal `no_policy`, `no_ceiling` or `ceiling_exceeded` */
    public function assertWithin(AdAccount $account, AdCampaign $campaign, string $kind, ?string $toDailyBudget): void
    {
        $current = AdMoney::cents($campaign->daily_budget);
        $target = match ($kind) {
            'budget_change' => AdMoney::cents($toDailyBudget ?? '0'),
            'resume' => $current,
            default => 0,
        };
        if ($kind === 'pause' || ($kind === 'budget_change' && $target <= $current)) {
            return;
        }
        $policyCeiling = $this->policyCeiling($account);
        if ($policyCeiling === null) {
            throw new Refusal('no_policy', 'Raising ad spend needs an active standing ad-change policy with a ceiling.', 422);
        }
        $budgetCeiling = $this->budgetCeiling($account, $campaign);
        if ($budgetCeiling === null) {
            throw new Refusal('no_ceiling', 'No authorized budget ceiling is set for this campaign or account.', 422);
        }
        $ceiling = min($policyCeiling, $budgetCeiling);
        if ($target > $ceiling) {
            throw new Refusal('ceiling_exceeded', 'The requested daily budget is above the authorized ceiling of '.AdMoney::format($ceiling).' '.$account->currency.'.', 422, [
                'ceiling' => AdMoney::format($ceiling), 'requested' => AdMoney::format($target), 'currency' => $account->currency,
            ]);
        }
    }

    /** The lowest `max_daily_budget` of the active standing policies covering the client, in the account currency. */
    private function policyCeiling(AdAccount $account): ?int
    {
        $lowest = null;
        $policies = StandingPolicy::query()->where('action', 'ad_change')->where('mode', 'standing')->where('active', true)
            ->where(fn ($q) => $q->where('client_id', $account->client_id)->orWhereNull('client_id'))->get();
        foreach ($policies as $policy) {
            $max = $policy->ceiling['max_daily_budget'] ?? null;
            if (! is_string($max) || ($policy->ceiling['currency'] ?? null) !== $account->currency) {
                continue;
            }
            $cents = AdMoney::cents($max);
            $lowest = $lowest === null ? $cents : min($lowest, $cents);
        }

        return $lowest;
    }

    /** The campaign's own ceiling if set, otherwise the account's. */
    private function budgetCeiling(AdAccount $account, AdCampaign $campaign): ?int
    {
        $rows = AdBudget::query()->where('ad_account_id', $account->id)->where('currency', $account->currency)
            ->where(fn ($q) => $q->where('campaign_id', $campaign->id)->orWhereNull('campaign_id'))->get();
        $own = $rows->firstWhere('campaign_id', $campaign->id) ?? $rows->firstWhere('campaign_id', null);

        return $own instanceof AdBudget ? AdMoney::cents($own->ceiling_amount) : null;
    }
}
