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
 * Instagram Graph API content publishing (Instagram with Facebook Login): create a media container
 * (`POST /{ig-user-id}/media`), wait until it is `FINISHED` for video, then `POST /{ig-user-id}/media_publish`.
 * Carousels create one child container per item first. The publishing limit is read from
 * `GET /{ig-user-id}/content_publishing_limit` before anything is created.
 */
final readonly class InstagramAdapter implements PublishAdapter
{
    public const POLL_ATTEMPTS = 6;

    public function __construct(private PlatformHttp $http) {}

    public function platform(): Platform
    {
        return Platform::Instagram;
    }

    public function formats(): array
    {
        return ['image', 'carousel', 'reel', 'story'];
    }

    public function assertSchedulable(string $format, CarbonImmutable $scheduledFor, CarbonImmutable $now): void
    {
        if ($scheduledFor->lessThanOrEqualTo($now)) {
            throw new Refusal('invalid_schedule', 'Choose a time in the future.', 422);
        }
    }

    public function plan(PublishRequest $request): array
    {
        $base = $this->base($request);
        $steps = [['step' => 'check_limit', 'method' => 'GET', 'url' => "{$base}/content_publishing_limit", 'body' => ['fields' => 'quota_usage,config']]];
        if ($request->format === 'carousel') {
            foreach ($request->media as $i => $m) {
                $steps[] = ['step' => 'create_child_'.($i + 1), 'method' => 'POST', 'url' => "{$base}/media", 'body' => [$this->mediaKey($m['kind']) => $m['url'], 'is_carousel_item' => true]];
            }
            $steps[] = ['step' => 'create_container', 'method' => 'POST', 'url' => "{$base}/media", 'body' => ['media_type' => 'CAROUSEL', 'children' => '<child container ids>', 'caption' => $request->caption]];
        } else {
            $steps[] = ['step' => 'create_container', 'method' => 'POST', 'url' => "{$base}/media", 'body' => $this->containerBody($request)];
        }
        if (in_array($request->format, ['reel', 'story'], true) && ($request->media[0]['kind'] ?? '') === 'video') {
            $steps[] = ['step' => 'wait_finished', 'method' => 'GET', 'url' => 'https://graph.facebook.com/'.config('integrations.graph_version').'/<container id>', 'body' => ['fields' => 'status_code']];
        }
        $steps[] = ['step' => 'publish', 'method' => 'POST', 'url' => "{$base}/media_publish", 'body' => ['creation_id' => '<container id>']];

        return $steps;
    }

    public function publish(PublishRequest $request, string $accessToken, ?string $resumeContainerId, callable $onContainer, ?callable $mayProceed = null): PublishOutcome
    {
        $base = $this->base($request);
        $auth = ['access_token' => $accessToken];
        $container = $resumeContainerId;
        if ($container === null) {
            $limit = $this->http->json('GET', "{$base}/content_publishing_limit", ['fields' => 'quota_usage,config'] + $auth)['data'][0] ?? null;
            if (is_array($limit) && isset($limit['quota_usage'], $limit['config']['quota_total']) && (int) $limit['quota_usage'] >= (int) $limit['config']['quota_total']) {
                throw new PlatformRejected('The Instagram publishing limit for the last 24 hours is used up.');
            }
            if ($request->format === 'carousel') {
                $children = [];
                foreach ($request->media as $m) {
                    $children[] = $this->create($base, [$this->mediaKey($m['kind']) => $m['url'], 'is_carousel_item' => 'true'] + $auth);
                }
                $container = $this->create($base, ['media_type' => 'CAROUSEL', 'children' => implode(',', $children), 'caption' => $request->caption] + $auth);
            } else {
                $container = $this->create($base, $this->containerBody($request) + $auth);
            }
            $onContainer($container);
        }
        $this->waitUntilFinished($container, $accessToken);
        if ($mayProceed !== null) {
            $mayProceed();
        }
        $published = $this->http->json('POST', "{$base}/media_publish", ['creation_id' => $container] + $auth);
        $id = $published['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new PlatformRejected('Instagram returned no media id for the published container.');
        }

        return new PublishOutcome($id);
    }

    private function base(PublishRequest $r): string
    {
        return 'https://graph.facebook.com/'.config('integrations.graph_version').'/'.$r->accountExternalId;
    }

    /** @param array<string, mixed> $body */
    private function create(string $base, array $body): string
    {
        $id = $this->http->json('POST', "{$base}/media", $body)['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new PlatformRejected('Instagram returned no container id.');
        }

        return $id;
    }

    /** @return array<string, mixed> */
    private function containerBody(PublishRequest $r): array
    {
        $media = $r->media[0] ?? throw new PlatformRejected('The post has no media.');

        return match ($r->format) {
            'image' => ['image_url' => $media['url'], 'caption' => $r->caption],
            'reel' => ['media_type' => 'REELS', 'video_url' => $media['url'], 'caption' => $r->caption],
            'story' => ['media_type' => 'STORIES', $this->mediaKey($media['kind']) => $media['url']],
            default => throw new PlatformRejected("Instagram cannot publish format {$r->format} this way."),
        };
    }

    private function mediaKey(string $kind): string
    {
        return $kind === 'video' ? 'video_url' : 'image_url';
    }

    private function waitUntilFinished(string $container, string $token): void
    {
        $url = 'https://graph.facebook.com/'.config('integrations.graph_version')."/{$container}";
        for ($i = 0; $i < self::POLL_ATTEMPTS; $i++) {
            $status = $this->http->json('GET', $url, ['fields' => 'status_code', 'access_token' => $token])['status_code'] ?? 'FINISHED';
            if ($status === 'FINISHED') {
                return;
            }
            if (in_array($status, ['ERROR', 'EXPIRED'], true)) {
                throw new PlatformRejected("Instagram could not process the media ({$status}).");
            }
            usleep((int) config('integrations.poll_interval_ms', 2000) * 1000);
        }

        // Still processing: a retry resumes from the stored container id.
        throw new TransportFailure('Instagram is still processing the media.');
    }
}
