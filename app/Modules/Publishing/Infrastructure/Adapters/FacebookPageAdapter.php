<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Infrastructure\Adapters;

use App\Modules\Integrations\Domain\Platform;
use App\Modules\Publishing\Domain\PlatformRejected;
use App\Modules\Publishing\Domain\PublishAdapter;
use App\Modules\Publishing\Domain\PublishOutcome;
use App\Modules\Publishing\Domain\PublishRequest;
use App\Modules\Publishing\Infrastructure\PlatformHttp;
use App\Modules\Shared\Domain\Refusal;
use Carbon\CarbonImmutable;

/**
 * Facebook Pages: `POST /{page-id}/photos` (url, caption) or `POST /{page-id}/feed` (message).
 * Facebook's native scheduling accepts a time from 10 minutes to 30 days ahead, so the schedule
 * is validated to that window when the publication is created; the post itself is published at its
 * time by the scheduler.
 */
final readonly class FacebookPageAdapter implements PublishAdapter
{
    public const MIN_LEAD_MINUTES = 10;

    public const MAX_LEAD_DAYS = 30;

    public function __construct(private PlatformHttp $http) {}

    public function platform(): Platform
    {
        return Platform::FacebookPage;
    }

    public function formats(): array
    {
        return ['photo', 'text'];
    }

    public function assertSchedulable(string $format, CarbonImmutable $scheduledFor, CarbonImmutable $now): void
    {
        if ($scheduledFor->lessThan($now->addMinutes(self::MIN_LEAD_MINUTES)) || $scheduledFor->greaterThan($now->addDays(self::MAX_LEAD_DAYS))) {
            throw new Refusal('invalid_schedule', 'Facebook Pages posts must be scheduled from 10 minutes to 30 days ahead.', 422);
        }
    }

    public function plan(PublishRequest $request): array
    {
        return [$this->call($request)];
    }

    public function publish(PublishRequest $request, string $accessToken, ?string $resumeContainerId, callable $onContainer, ?callable $mayProceed = null): PublishOutcome
    {
        $call = $this->call($request);
        if ($mayProceed !== null) {
            $mayProceed();
        }
        $r = $this->http->json('POST', $call['url'], $call['body'] + ['access_token' => $accessToken]);
        $id = $r['post_id'] ?? $r['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new PlatformRejected('Facebook returned no post id.');
        }

        return new PublishOutcome($id);
    }

    /** @return array{step: string, method: string, url: string, body: array<string, mixed>} */
    private function call(PublishRequest $r): array
    {
        $base = 'https://graph.facebook.com/'.config('integrations.graph_version').'/'.$r->accountExternalId;
        if ($r->format === 'photo') {
            $url = $r->media[0]['url'] ?? throw new PlatformRejected('The photo post has no image.');

            return ['step' => 'create_photo_post', 'method' => 'POST', 'url' => "{$base}/photos", 'body' => ['url' => $url, 'caption' => $r->caption, 'published' => true]];
        }

        return ['step' => 'create_feed_post', 'method' => 'POST', 'url' => "{$base}/feed", 'body' => ['message' => $r->caption, 'published' => true]];
    }
}
