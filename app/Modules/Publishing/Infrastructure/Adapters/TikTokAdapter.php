<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Infrastructure\Adapters;

use App\Modules\Integrations\Domain\Platform;
use App\Modules\Publishing\Domain\PlatformRejected;
use App\Modules\Publishing\Domain\PublishAdapter;
use App\Modules\Publishing\Domain\PublishOutcome;
use App\Modules\Publishing\Domain\PublishRequest;
use App\Modules\Publishing\Domain\TransportFailure;
use App\Modules\Publishing\Infrastructure\PlatformHttp;
use App\Modules\Shared\Domain\Refusal;
use Carbon\CarbonImmutable;

/**
 * TikTok Content Posting API, Direct Post: `POST /v2/post/publish/video/init/` with a pulled URL,
 * then `POST /v2/post/publish/status/fetch/` until `PUBLISH_COMPLETE`. Until the app passes the
 * audit every post is private (`SELF_ONLY`); the request's privacy comes from the stored audit
 * state, never from the caller.
 */
final readonly class TikTokAdapter implements PublishAdapter
{
    private const API = 'https://open.tiktokapis.com/v2/post/publish';

    public function __construct(private PlatformHttp $http) {}

    public function platform(): Platform
    {
        return Platform::TikTok;
    }

    public function formats(): array
    {
        return ['video'];
    }

    public function assertSchedulable(string $format, CarbonImmutable $scheduledFor, CarbonImmutable $now): void
    {
        if ($scheduledFor->lessThanOrEqualTo($now)) {
            throw new Refusal('invalid_schedule', 'Choose a time in the future.', 422);
        }
    }

    public function plan(PublishRequest $request): array
    {
        return [
            ['step' => 'init_direct_post', 'method' => 'POST', 'url' => self::API.'/video/init/', 'body' => $this->init($request)],
            ['step' => 'fetch_status', 'method' => 'POST', 'url' => self::API.'/status/fetch/', 'body' => ['publish_id' => '<publish id>']],
        ];
    }

    public function publish(PublishRequest $request, string $accessToken, ?string $resumeContainerId, callable $onContainer, ?callable $mayProceed = null): PublishOutcome
    {
        $publishId = $resumeContainerId;
        if ($publishId === null) {
            if ($mayProceed !== null) {
                $mayProceed();
            }
            $init = $this->http->json('POST', self::API.'/video/init/', $this->init($request), $accessToken);
            $publishId = $init['data']['publish_id'] ?? null;
            if (! is_string($publishId) || $publishId === '') {
                throw new PlatformRejected('TikTok returned no publish id.');
            }
            $onContainer($publishId);
        }
        $status = $this->http->json('POST', self::API.'/status/fetch/', ['publish_id' => $publishId], $accessToken)['data']['status'] ?? '';
        if ($status === 'PUBLISH_COMPLETE') {
            return new PublishOutcome($publishId);
        }
        if ($status === 'FAILED') {
            throw new PlatformRejected('TikTok could not publish the video.');
        }

        throw new TransportFailure("TikTok has not finished the post yet ({$status}).");
    }

    /** @return array<string, mixed> */
    private function init(PublishRequest $r): array
    {
        $video = $r->media[0]['url'] ?? throw new PlatformRejected('The TikTok post has no video.');

        return [
            'post_info' => ['title' => mb_substr($r->caption, 0, 2200), 'privacy_level' => $r->tiktokPrivacy, 'disable_comment' => false],
            'source_info' => ['source' => 'PULL_FROM_URL', 'video_url' => $video],
        ];
    }
}
