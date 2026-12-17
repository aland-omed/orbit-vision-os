<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Infrastructure;

use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Metrics\Domain\InsightsParser;
use App\Modules\Metrics\Domain\InsightsSource;
use App\Modules\Metrics\Domain\InsightWindow;
use App\Modules\Publishing\Domain\PlatformRejected;
use App\Modules\Publishing\Infrastructure\PlatformHttp;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;

/**
 * Live Graph API insights for Instagram media (`GET /{media-id}/insights`) and Facebook Page posts.
 * Only used for a publication that really published through a live account; never for test mode.
 */
final readonly class MetaInsightsSource implements InsightsSource
{
    private const INSTAGRAM = ['reach', 'likes', 'comments', 'shares', 'saved', 'total_interactions'];

    private const INSTAGRAM_STORY = ['reach', 'replies', 'views', 'total_interactions'];

    private const FACEBOOK = ['post_impressions_unique', 'post_engaged_users', 'post_clicks'];

    public function __construct(private PlatformHttp $http, private DatabaseScope $scope) {}

    public function label(): string
    {
        return 'live';
    }

    public function fetch(Publication $publication, InsightWindow $window): array
    {
        if ($publication->status !== 'published' || $publication->mode !== 'live' || $publication->external_post_id === null) {
            throw new PlatformRejected('Only a post that was really published has insights to read.');
        }
        $account = $this->scope->runAsOwner(fn () => ConnectedAccount::query()->find($publication->account_id));
        $token = $account instanceof ConnectedAccount ? $account->accessToken() : null;
        if ($token === null) {
            throw new PlatformRejected('The account has no token; reconnect it.');
        }
        $metrics = match (true) {
            $publication->platform === 'facebook_page' => self::FACEBOOK,
            $publication->format === 'story' => self::INSTAGRAM_STORY,
            default => self::INSTAGRAM,
        };
        $response = $this->http->json('GET', 'https://graph.facebook.com/'.config('integrations.graph_version')."/{$publication->external_post_id}/insights", ['metric' => implode(',', $metrics), 'access_token' => $token]);

        return InsightsParser::parse($response);
    }
}
