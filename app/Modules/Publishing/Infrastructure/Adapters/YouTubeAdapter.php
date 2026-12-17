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
 * YouTube Data API `videos.insert` with the resumable upload protocol. One upload costs 1600
 * quota units of the 10,000 daily, so `PublishPublication` refuses a seventh upload of the day
 * (`MAX_UPLOADS_PER_DAY`) before calling.
 */
final readonly class YouTubeAdapter implements PublishAdapter
{
    public const UPLOAD_COST_UNITS = 1600;

    public const DAILY_QUOTA_UNITS = 10_000;

    public const MAX_UPLOADS_PER_DAY = 6;

    private const UPLOAD = 'https://www.googleapis.com/upload/youtube/v3/videos';

    public function __construct(private PlatformHttp $http) {}

    public function platform(): Platform
    {
        return Platform::YouTube;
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
            ['step' => 'start_resumable_upload', 'method' => 'POST', 'url' => self::UPLOAD.'?uploadType=resumable&part=snippet,status', 'body' => $this->metadata($request)],
            ['step' => 'upload_video_bytes', 'method' => 'PUT', 'url' => '<resumable session url>', 'body' => ['video_url' => $request->media[0]['url'] ?? null]],
        ];
    }

    public function publish(PublishRequest $request, string $accessToken, ?string $resumeContainerId, callable $onContainer, ?callable $mayProceed = null): PublishOutcome
    {
        $video = $request->media[0]['url'] ?? throw new PlatformRejected('The YouTube post has no video.');
        $session = $this->http->send('POST', self::UPLOAD.'?uploadType=resumable&part=snippet,status', $this->metadata($request), $accessToken, false, ['X-Upload-Content-Type' => 'video/*']);
        $location = $session->header('Location');
        if ($location === '') {
            throw new PlatformRejected('YouTube returned no upload session.');
        }
        $bytes = $this->http->send('GET', $video)->body();
        if ($mayProceed !== null) {
            $mayProceed();
        }
        $r = $this->http->send('PUT', $location, [], $accessToken, false, ['Content-Type' => 'video/*'], $bytes);
        $id = $r->json('id');
        if (! is_string($id) || $id === '') {
            throw new PlatformRejected('YouTube returned no video id.');
        }

        return new PublishOutcome($id);
    }

    /** @return array<string, mixed> */
    private function metadata(PublishRequest $r): array
    {
        return ['snippet' => ['title' => mb_substr($r->caption, 0, 100), 'description' => $r->caption], 'status' => ['privacyStatus' => 'private']];
    }
}
