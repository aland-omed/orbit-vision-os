<?php

declare(strict_types=1);

namespace App\Modules\Ads\Infrastructure;

use App\Modules\Ads\Domain\AdMoney;
use App\Modules\Ads\Domain\AdsGateway;
use App\Modules\Publishing\Domain\PlatformRejected;
use App\Modules\Publishing\Infrastructure\PlatformHttp;

/**
 * Google Ads API (REST): `googleAds:search` for reads, `campaignBudgets:mutate` and `campaigns:mutate`
 * for writes. Reads work at Explorer or Basic access; writes stay in test mode until the account's
 * tier and `ORBIT_ADS_WRITES_LIVE` allow them. The API version is pinned here.
 *
 * @phpstan-import-type CampaignRow from AdsGateway
 * @phpstan-import-type PlanStep from AdsGateway
 */
final readonly class GoogleAdsGateway implements AdsGateway
{
    public const API = 'https://googleads.googleapis.com/v21';

    private const QUERY = "SELECT campaign.id, campaign.name, campaign.status, campaign_budget.resource_name, campaign_budget.amount_micros, metrics.cost_micros, metrics.clicks, metrics.impressions, metrics.conversions FROM campaign WHERE campaign.status != 'REMOVED' AND segments.date DURING LAST_30_DAYS";

    public function __construct(private PlatformHttp $http) {}

    public function read(AdAccount $account, string $accessToken): array
    {
        $customer = $this->customer($account);
        $response = $this->http->send('POST', self::API."/customers/{$customer}/googleAds:search", ['query' => self::QUERY, 'pageSize' => 100], $accessToken, false, $this->headers())->json();

        return self::parse(is_array($response) ? $response : []);
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<CampaignRow>
     */
    public static function parse(array $response): array
    {
        $rows = [];
        foreach ((array) ($response['results'] ?? []) as $r) {
            if (! is_array($r) || ! isset($r['campaign']['id'])) {
                continue;
            }
            $rows[] = [
                'external_id' => (string) $r['campaign']['id'], 'name' => (string) ($r['campaign']['name'] ?? ''), 'status' => strtolower((string) ($r['campaign']['status'] ?? 'unknown')),
                'daily_budget' => AdMoney::format((int) round(((int) ($r['campaignBudget']['amountMicros'] ?? 0)) / 10_000)),
                'metrics' => [
                    'spend' => round(((int) ($r['metrics']['costMicros'] ?? 0)) / 1_000_000, 2), 'clicks' => (int) ($r['metrics']['clicks'] ?? 0),
                    'impressions' => (int) ($r['metrics']['impressions'] ?? 0), 'conversions' => (float) ($r['metrics']['conversions'] ?? 0), 'budget_resource' => (string) ($r['campaignBudget']['resourceName'] ?? ''),
                ],
            ];
        }

        return $rows;
    }

    public function plan(AdAccount $account, AdCampaign $campaign, array $change): array
    {
        $customer = $this->customer($account);
        if ($change['kind'] === 'budget_change') {
            $resource = (string) ($campaign->metrics['budget_resource'] ?? "customers/{$customer}/campaignBudgets/<budget id>");

            return [['step' => 'update_campaign_budget', 'method' => 'POST', 'url' => self::API."/customers/{$customer}/campaignBudgets:mutate",
                'body' => ['operations' => [['update' => ['resourceName' => $resource, 'amountMicros' => (string) (AdMoney::cents($change['to_daily_budget'] ?? '0') * 10_000)], 'updateMask' => 'amount_micros']]]]];
        }

        return [['step' => 'update_campaign_status', 'method' => 'POST', 'url' => self::API."/customers/{$customer}/campaigns:mutate",
            'body' => ['operations' => [['update' => ['resourceName' => "customers/{$customer}/campaigns/{$campaign->external_id}", 'status' => ($change['to_status'] ?? 'paused') === 'paused' ? 'PAUSED' : 'ENABLED'], 'updateMask' => 'status']]]]];
    }

    public function apply(AdAccount $account, AdCampaign $campaign, array $change, string $accessToken): void
    {
        foreach ($this->plan($account, $campaign, $change) as $step) {
            $this->http->send($step['method'], $step['url'], $step['body'], $accessToken, false, $this->headers());
        }
    }

    private function customer(AdAccount $a): string
    {
        $id = preg_replace('/\D/', '', (string) $a->external_id) ?? '';
        if ($id === '') {
            throw new PlatformRejected('The Google Ads account has no customer id.');
        }

        return $id;
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['developer-token' => (string) config('integrations.apps.google_ads.developer_token')];
    }
}
