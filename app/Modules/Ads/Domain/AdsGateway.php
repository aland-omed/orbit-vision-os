<?php

declare(strict_types=1);

namespace App\Modules\Ads\Domain;

use App\Modules\Ads\Infrastructure\AdAccount;
use App\Modules\Ads\Infrastructure\AdCampaign;
use App\Modules\Publishing\Domain\PlatformRejected;
use App\Modules\Publishing\Domain\TransportFailure;

/**
 * One ad platform's API: read campaigns, and (behind the gate) write a change. `plan()` is pure and
 * is what test mode records; `apply()` is reached only through `ApplyAdChange`.
 *
 * @phpstan-type CampaignRow array{external_id: string, name: string, status: string, daily_budget: string, metrics: array<string, int|float|string>}
 * @phpstan-type PlanStep array{step: string, method: string, url: string, body: array<string, mixed>}
 */
interface AdsGateway
{
    /**
     * @return list<CampaignRow>
     *
     * @throws TransportFailure
     * @throws PlatformRejected
     */
    public function read(AdAccount $account, string $accessToken): array;

    /**
     * @param  array{kind: string, to_daily_budget?: string, to_status?: string}  $change
     * @return list<PlanStep>
     */
    public function plan(AdAccount $account, AdCampaign $campaign, array $change): array;

    /**
     * @param  array{kind: string, to_daily_budget?: string, to_status?: string}  $change
     *
     * @throws TransportFailure
     * @throws PlatformRejected
     */
    public function apply(AdAccount $account, AdCampaign $campaign, array $change, string $accessToken): void;
}
