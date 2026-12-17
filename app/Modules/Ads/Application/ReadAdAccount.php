<?php

declare(strict_types=1);

namespace App\Modules\Ads\Application;

use App\Modules\Ads\Infrastructure\AdAccount;
use App\Modules\Ads\Infrastructure\AdCampaign;
use App\Modules\Ads\Infrastructure\FixtureAds;
use App\Modules\Integrations\Application\ResolveMode;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reads an ad account's campaigns and stores the snapshot. A connected, non-test account whose app
 * is approved is read live; anything else gets the recorded fixture, and every row says which.
 */
final readonly class ReadAdAccount
{
    public function __construct(private DatabaseScope $scope, private ResolveMode $mode, private AdsGateways $gateways, private FixtureAds $fixtures) {}

    /** @return array{source: string, reason: string|null, campaigns: int} */
    public function handle(AdAccount $account): array
    {
        return $this->scope->runAsOwner(function () use ($account): array {
            $connected = ConnectedAccount::query()->find($account->account_id);
            $decision = $connected instanceof ConnectedAccount ? $this->mode->forAccount($connected) : null;
            $token = $connected?->accessToken();
            $live = $decision !== null && $decision->live;
            $rows = $live
                ? $this->gateways->for($account->platform)->read($account, (string) $token)
                : $this->fixtures->campaigns($account);
            $source = $live ? 'live' : 'recorded_fixture';
            $now = CarbonImmutable::now();
            DB::transaction(function () use ($account, $rows, $source, $now): void {
                foreach ($rows as $r) {
                    AdCampaign::query()->updateOrCreate(
                        ['ad_account_id' => $account->id, 'external_id' => $r['external_id']],
                        ['client_id' => $account->client_id, 'name' => mb_substr($r['name'], 0, 200), 'status' => $r['status'], 'daily_budget' => $r['daily_budget'], 'metrics' => $r['metrics'], 'source' => $source, 'snapshot_at' => $now],
                    );
                }
            });

            return ['source' => $source, 'reason' => $live ? null : ($decision->reason ?? 'no_account'), 'campaigns' => count($rows)];
        });
    }
}
