<?php

declare(strict_types=1);

namespace App\Modules\Ads\Application;

use App\Modules\Ads\Domain\AdsGateway;
use App\Modules\Ads\Infrastructure\GoogleAdsGateway;
use App\Modules\Ads\Infrastructure\MetaAdsGateway;
use Illuminate\Contracts\Container\Container;

/** The platform gateway of an ad account. */
final readonly class AdsGateways
{
    public function __construct(private Container $container) {}

    public function for(string $platform): AdsGateway
    {
        return $platform === 'google_ads' ? $this->container->make(GoogleAdsGateway::class) : $this->container->make(MetaAdsGateway::class);
    }
}
