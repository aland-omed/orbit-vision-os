<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Application;

use App\Modules\Integrations\Domain\Platform;
use App\Modules\Publishing\Domain\PublishAdapter;
use App\Modules\Publishing\Infrastructure\Adapters\FacebookPageAdapter;
use App\Modules\Publishing\Infrastructure\Adapters\InstagramAdapter;
use App\Modules\Publishing\Infrastructure\Adapters\TikTokAdapter;
use App\Modules\Publishing\Infrastructure\Adapters\YouTubeAdapter;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/** The publishing adapter of a platform. Ad platforms have none. */
final readonly class AdapterRegistry
{
    public function __construct(private Container $container) {}

    public function for(Platform $platform): PublishAdapter
    {
        return match ($platform) {
            Platform::Instagram => $this->container->make(InstagramAdapter::class),
            Platform::FacebookPage => $this->container->make(FacebookPageAdapter::class),
            Platform::TikTok => $this->container->make(TikTokAdapter::class),
            Platform::YouTube => $this->container->make(YouTubeAdapter::class),
            default => throw new InvalidArgumentException("{$platform->value} has no publishing adapter."),
        };
    }
}
