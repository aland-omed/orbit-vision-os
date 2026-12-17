<?php

declare(strict_types=1);

namespace App\Modules\Radar\Infrastructure;

use App\Modules\Policy\Domain\WebDomainPolicy;
use App\Modules\Radar\Domain\NewsFeed;
use App\Modules\Radar\Domain\RssParser;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reads the feed named by `orbit.radar.news_feed_url` (env ORBIT_RADAR_NEWS_FEED_URL). The repository
 * names no feed URL, so with none configured the source is `not_available`; it is never guessed.
 * The URL must be https and on the web domain policy.
 */
final class HttpNewsFeed implements NewsFeed
{
    public function status(): array
    {
        $url = $this->url();
        if ($url === null) {
            return ['state' => 'not_available', 'reason' => 'ORBIT_RADAR_NEWS_FEED_URL is not set to an https URL on the web domain policy.'];
        }

        return ['state' => 'ok', 'reason' => null];
    }

    public function items(int $limit): array
    {
        $url = $this->url();
        if ($url === null) {
            return [];
        }
        try {
            $response = Http::timeout(10)->withHeaders(['Accept' => 'application/rss+xml, application/xml'])->get($url);
        } catch (Throwable) {
            return [];
        }

        return $response->successful() ? RssParser::parse(substr($response->body(), 0, 2_000_000), $limit) : [];
    }

    private function url(): ?string
    {
        $url = config('orbit.radar.news_feed_url');

        return is_string($url) && str_starts_with($url, 'https://') && WebDomainPolicy::allows($url) ? $url : null;
    }
}
