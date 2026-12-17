<?php

declare(strict_types=1);

namespace App\Modules\Ads\Infrastructure;

use App\Modules\Ads\Domain\AdMoney;
use App\Modules\Ads\Domain\AdsGateway;
use App\Modules\Publishing\Infrastructure\PlatformHttp;

/**
 * Meta Marketing API: `GET /act_{id}/campaigns` with `daily_budget` in minor units, campaign
 * insights for 30 days, and `POST /{campaign-id}` for writes. Only campaign-level budgets are
 * handled; ad-set budgets are a documented limitation.
 *
 * @phpstan-import-type CampaignRow from AdsGateway
 * @phpstan-import-type PlanStep from AdsGateway
 */
final readonly class MetaAdsGateway implements AdsGateway
{
    public function __construct(private PlatformHttp $http) {}

    public function read(AdAccount $account, string $accessToken): array
    {
        $base = $this->base().'/act_'.$this->actId($account);
        $campaigns = $this->http->json('GET', "{$base}/campaigns", ['fields' => 'id,name,status,daily_budget', 'limit' => 100, 'access_token' => $accessToken]);
        $insights = $this->http->json('GET', "{$base}/insights", ['level' => 'campaign', 'fields' => 'campaign_id,spend,clicks,impressions,actions', 'date_preset' => 'last_30d', 'limit' => 100, 'access_token' => $accessToken]);

        return self::parse($campaigns, $insights);
    }

    /**
     * @param  array<string, mixed>  $campaigns
     * @param  array<string, mixed>  $insights
     * @return list<CampaignRow>
     */
    public static function parse(array $campaigns, array $insights): array
    {
        $byCampaign = [];
        foreach ((array) ($insights['data'] ?? []) as $i) {
            if (is_array($i) && isset($i['campaign_id'])) {
                $conversions = 0.0;
                foreach ((array) ($i['actions'] ?? []) as $action) {
                    if (is_array($action) && in_array($action['action_type'] ?? '', ['purchase', 'lead', 'offsite_conversion.fb_pixel_purchase'], true)) {
                        $conversions += (float) ($action['value'] ?? 0);
                    }
                }
                $byCampaign[(string) $i['campaign_id']] = ['spend' => (float) ($i['spend'] ?? 0), 'clicks' => (int) ($i['clicks'] ?? 0), 'impressions' => (int) ($i['impressions'] ?? 0), 'conversions' => $conversions];
            }
        }
        $rows = [];
        foreach ((array) ($campaigns['data'] ?? []) as $c) {
            if (! is_array($c) || ! isset($c['id'])) {
                continue;
            }
            $rows[] = ['external_id' => (string) $c['id'], 'name' => (string) ($c['name'] ?? ''), 'status' => strtolower((string) ($c['status'] ?? 'unknown')),
                'daily_budget' => AdMoney::format((int) ($c['daily_budget'] ?? 0)),
                'metrics' => $byCampaign[(string) $c['id']] ?? ['spend' => 0.0, 'clicks' => 0, 'impressions' => 0, 'conversions' => 0.0]];
        }

        return $rows;
    }

    public function plan(AdAccount $account, AdCampaign $campaign, array $change): array
    {
        $url = $this->base().'/'.$campaign->external_id;
        if ($change['kind'] === 'budget_change') {
            return [['step' => 'update_campaign_budget', 'method' => 'POST', 'url' => $url, 'body' => ['daily_budget' => (string) AdMoney::cents($change['to_daily_budget'] ?? '0')]]];
        }

        return [['step' => 'update_campaign_status', 'method' => 'POST', 'url' => $url, 'body' => ['status' => ($change['to_status'] ?? 'paused') === 'paused' ? 'PAUSED' : 'ACTIVE']]];
    }

    public function apply(AdAccount $account, AdCampaign $campaign, array $change, string $accessToken): void
    {
        foreach ($this->plan($account, $campaign, $change) as $step) {
            $this->http->json($step['method'], $step['url'], $step['body'] + ['access_token' => $accessToken]);
        }
    }

    private function base(): string
    {
        return 'https://graph.facebook.com/'.config('integrations.graph_version');
    }

    private function actId(AdAccount $a): string
    {
        return preg_replace('/\D/', '', (string) $a->external_id) ?? '';
    }
}
