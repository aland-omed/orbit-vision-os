<?php

declare(strict_types=1);

namespace App\Modules\Ads\Infrastructure;

use App\Modules\Ads\Domain\AdsGateway;
use RuntimeException;

/**
 * Recorded sample campaigns from `database/fixtures/ads/{platform}.json`, used when an ad account
 * is not connected to a live platform. Rows from it carry `recorded_fixture`.
 *
 * @phpstan-import-type CampaignRow from AdsGateway
 */
final class FixtureAds
{
    /** @return list<CampaignRow> */
    public function campaigns(AdAccount $account): array
    {
        $file = base_path("database/fixtures/ads/{$account->platform}.json");
        if (! is_file($file)) {
            throw new RuntimeException("No recorded ads fixture for {$account->platform}.");
        }
        $doc = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

        /** @var list<CampaignRow> $rows */
        $rows = is_array($doc) ? array_values((array) ($doc['campaigns'] ?? [])) : [];

        return $rows;
    }
}
