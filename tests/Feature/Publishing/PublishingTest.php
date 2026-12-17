<?php

declare(strict_types=1);

use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Integrations\Infrastructure\PlatformApp;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Publishing\Application\PublishPublication;
use App\Modules\Publishing\Domain\TransportFailure;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Publishing\Infrastructure\PublishPublicationJob;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../../Support/phase6.php';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['integrations.poll_interval_ms' => 0]);
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->client = makeClient('Publishing client');
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
    $this->base = "/api/v1/clients/{$this->client->id}";
    $this->n = 0;
});

function pubCreate(array $over = [], ?string $account = null, ?string $artifact = null): TestResponse
{
    $t = test();
    $t->n++;
    $body = $over + [
        'artifact_id' => $artifact ?? p6Artifact($t->client, $t->owner, 'pub-art-'.$t->n),
        'account_id' => $account ?? p6Account($t->client, 'instagram')->id,
        'format' => 'image', 'caption' => 'Fresh bread every morning', 'media' => [['url' => 'https://cdn.example/a.jpg', 'kind' => 'image']],
        'scheduled_for' => CarbonImmutable::now()->addHours(3)->toIso8601String(),
    ];

    return $t->withHeader('Idempotency-Key', 'pub:'.Str::uuid7())->postJson($t->base.'/publications', $body);
}

function pubDecide(string $approval, string $decision): TestResponse
{
    return test()->withHeader('Idempotency-Key', 'dec:'.Str::uuid7())->postJson("/api/v1/approvals/external/{$approval}", ['decision' => $decision]);
}

function pubPolicy(array $ceiling = ['platforms' => ['instagram'], 'max_per_day' => 2]): string
{
    return test()->withHeader('Idempotency-Key', 'pol:'.Str::uuid7())->postJson(test()->base.'/policies', ['action' => 'publish', 'ceiling' => $ceiling])->assertCreated()->json('data.policy.id');
}

function pubRow(string $id): Publication
{
    return asOwner(fn () => Publication::query()->findOrFail($id));
}

function pubEvents(string $type): int
{
    return asOwner(fn () => DB::table('events')->where('type', $type)->count());
}

function pubFakeInstagram(): void
{
    Http::fake([
        'graph.facebook.com/*/content_publishing_limit*' => Http::response(['data' => [['quota_usage' => 3, 'config' => ['quota_total' => 100]]]]),
        'graph.facebook.com/*/acct-1/media' => Http::response(['id' => 'container-1']),
        'graph.facebook.com/*/container-1*' => Http::response(['status_code' => 'FINISHED']),
        'graph.facebook.com/*/acct-1/media_publish' => Http::response(['id' => '17900000000000001']),
    ]);
}

describe('creating a publication', function (): void {
    it('refuses an artifact that is not approved', function (): void {
        $draft = p6Artifact($this->client, $this->owner, 'draft-art', 'graphic', 'rejected');
        pubCreate([], null, $draft)->assertStatus(422)->assertJsonPath('error.code', 'artifact_not_approved');
        expect(asOwner(fn () => Publication::query()->count()))->toBe(0);
    });

    it('opens a pending approval row and nothing else when no policy covers it', function (): void {
        $res = pubCreate()->assertCreated();
        expect($res->json('data.publication.status'))->toBe('pending_approval')->and($res->json('data.publication.approval_id'))->not->toBeNull()->and($res->json('data.publication.policy_id'))->toBeNull();
        expect(pubEvents('publish.scheduled'))->toBe(1);
        Http::assertNothingSent();
    });

    it('creates one publication per artifact version and platform', function (): void {
        $artifact = p6Artifact($this->client, $this->owner, 'same-art');
        $account = p6Account($this->client, 'instagram')->id;
        $first = pubCreate([], $account, $artifact)->assertCreated()->json('data.publication.id');
        $second = pubCreate(['caption' => 'A different caption'], $account, $artifact)->json('data.publication.id');
        expect($second)->toBe($first)->and(asOwner(fn () => Publication::query()->count()))->toBe(1);
    });

    it('refuses formats and media a platform cannot take, and an account of another client', function (): void {
        pubCreate(['format' => 'video'])->assertStatus(422)->assertJsonPath('error.code', 'format_not_supported');
        pubCreate(['format' => 'reel'])->assertStatus(422)->assertJsonPath('error.code', 'format_not_supported');
        $other = makeClient('Other client');
        pubCreate([], p6Account($other, 'instagram')->id)->assertStatus(422)->assertJsonPath('error.code', 'account_not_found');
    });

    it('holds Facebook Pages to the 10 minute to 30 day scheduling window', function (): void {
        $page = p6Account($this->client, 'facebook_page')->id;
        $photo = ['format' => 'photo'];
        pubCreate($photo + ['scheduled_for' => CarbonImmutable::now()->addMinutes(5)->toIso8601String()], $page)->assertStatus(422)->assertJsonPath('error.code', 'invalid_schedule');
        pubCreate($photo + ['scheduled_for' => CarbonImmutable::now()->addDays(31)->toIso8601String()], $page)->assertStatus(422)->assertJsonPath('error.code', 'invalid_schedule');
        pubCreate($photo + ['scheduled_for' => CarbonImmutable::now()->addMinutes(11)->toIso8601String()], $page)->assertCreated();
        pubCreate(['format' => 'text', 'media' => [], 'scheduled_for' => CarbonImmutable::now()->addDays(29)->toIso8601String()], $page)->assertCreated();
    });
});

describe('the gate', function (): void {
    it('never calls an adapter for a publication without an approved approval row or an active policy', function (): void {
        Queue::fake();
        $acct = p6Account($this->client, 'instagram', true);
        $id = pubCreate([], $acct->id)->assertCreated()->json('data.publication.id');
        // Pending approval: the action does nothing.
        expect(app(PublishPublication::class)->handle($id)?->status)->toBe('pending_approval');
        // Forced to scheduled with a pending approval: the gate still refuses.
        asOwner(fn () => Publication::query()->whereKey($id)->update(['status' => 'scheduled']));
        $row = app(PublishPublication::class)->handle($id);
        expect($row?->status)->toBe('blocked')->and($row?->last_error)->toBe('requires_approval')->and(pubEvents('publish.blocked'))->toBe(1);
        Http::assertNothingSent();
    });

    it('refuses a rejected approval and cancels the publication', function (): void {
        $res = pubCreate()->assertCreated();
        pubDecide($res->json('data.publication.approval_id'), 'reject')->assertOk();
        expect(pubRow($res->json('data.publication.id'))->status)->toBe('cancelled');
        expect(app(PublishPublication::class)->handle($res->json('data.publication.id'))?->status)->toBe('cancelled');
        Http::assertNothingSent();
    });

    it('decides an approval once, replays the same decision and refuses the opposite', function (): void {
        $approval = pubCreate()->assertCreated()->json('data.publication.approval_id');
        pubDecide($approval, 'approve')->assertOk()->assertJsonPath('data.approval.status', 'approved');
        pubDecide($approval, 'approve')->assertOk();
        pubDecide($approval, 'reject')->assertStatus(409)->assertJsonPath('error.code', 'already_decided');
        expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::table('external_approvals')->where('id', $approval)->update(['status' => 'rejected']))))->toThrow(QueryException::class);
    });

    it('lets only a user with approve-publish-ads decide', function (): void {
        $approval = pubCreate()->assertCreated()->json('data.publication.approval_id');
        $editor = asOwner(fn () => User::factory()->role(Role::Editor)->create());
        $this->actingAs($editor);
        pubDecide($approval, 'approve')->assertForbidden();
        expect(asOwner(fn () => DB::table('external_approvals')->where('id', $approval)->value('status')))->toBe('pending');
    });

    it('holds a scheduled post while the emergency stop is on and sends it after resume, with no call in between', function (): void {
        $acct = p6Account($this->client, 'instagram', true);
        $res = pubCreate([], $acct->id)->assertCreated();
        pubDecide($res->json('data.publication.approval_id'), 'approve')->assertOk();
        $id = $res->json('data.publication.id');
        asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));
        expect(app(PublishPublication::class)->handle($id)?->status)->toBe('scheduled');
        app(PublishPublication::class)->handle($id);
        Http::assertNothingSent();
        expect(pubEvents('publish.blocked'))->toBe(1);
        asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => false]]));
        pubFakeInstagram();
        expect(app(PublishPublication::class)->handle($id)?->status)->toBe('published');
    });

    it('holds a post while its own client is paused', function (): void {
        $acct = p6Account($this->client, 'instagram', true);
        $res = pubCreate([], $acct->id)->assertCreated();
        pubDecide($res->json('data.publication.approval_id'), 'approve')->assertOk();
        asOwner(fn () => DB::table('clients')->where('id', $this->client->id)->update(['ai_paused_at' => now()]));
        expect(app(PublishPublication::class)->handle($res->json('data.publication.id'))?->status)->toBe('scheduled');
        Http::assertNothingSent();
    });
});

describe('standing policies', function (): void {
    it('schedules directly under a policy and respects its per-day ceiling', function (): void {
        $policy = pubPolicy(['platforms' => ['instagram'], 'max_per_day' => 1]);
        $first = pubCreate()->assertCreated();
        expect($first->json('data.publication.status'))->toBe('scheduled')->and($first->json('data.publication.policy_id'))->toBe($policy)->and($first->json('data.publication.approval_id'))->toBeNull();
        $second = pubCreate()->assertCreated();
        expect($second->json('data.publication.status'))->toBe('pending_approval');
    });

    it('does not cover a platform outside the policy', function (): void {
        pubPolicy(['platforms' => ['tiktok'], 'max_per_day' => 5]);
        expect(pubCreate()->assertCreated()->json('data.publication.status'))->toBe('pending_approval');
    });

    it('refuses a policy without a ceiling', function (): void {
        $this->withHeader('Idempotency-Key', 'pol:bad1')->postJson($this->base.'/policies', ['action' => 'publish', 'ceiling' => []])->assertStatus(422);
        $this->withHeader('Idempotency-Key', 'pol:bad2')->postJson($this->base.'/policies', ['action' => 'publish', 'ceiling' => ['platforms' => ['instagram']]])->assertStatus(422);
        expect(asOwner(fn () => DB::table('policies')->count()))->toBe(0);
    });

    it('stops a scheduled post when its policy is deactivated before the send', function (): void {
        $policy = pubPolicy();
        $acct = p6Account($this->client, 'instagram', true);
        $id = pubCreate([], $acct->id)->assertCreated()->json('data.publication.id');
        $this->postJson("/api/v1/policies/{$policy}/deactivate")->assertOk();
        expect(app(PublishPublication::class)->handle($id)?->status)->toBe('blocked');
        Http::assertNothingSent();
    });
});

describe('test mode', function (): void {
    it('records what would be sent and never reports published', function (): void {
        $res = pubCreate()->assertCreated();
        pubDecide($res->json('data.publication.approval_id'), 'approve')->assertOk();
        $id = $res->json('data.publication.id');
        $row = app(PublishPublication::class)->handle($id);
        expect($row?->status)->toBe('test_recorded')->and($row?->mode)->toBe('test')->and($row?->mode_reason)->toBe('test_account')
            ->and($row?->external_post_id)->toBeNull()->and($row?->published_at)->toBeNull();
        $steps = collect($row?->would_send)->pluck('step')->all();
        expect($steps)->toBe(['check_limit', 'create_container', 'publish'])
            ->and($row?->would_send[1]['body']['image_url'])->toBe('https://cdn.example/a.jpg')
            ->and(json_encode($row?->would_send))->not->toContain('access_token');
        expect(pubEvents('publish.test_recorded'))->toBe(1)->and(pubEvents('publish.completed'))->toBe(0);
        Http::assertNothingSent();
        // The list says so, in the API's own words.
        $list = $this->getJson($this->base.'/publications')->assertOk()->json('data.publications.0');
        expect($list['status'])->toBe('test_recorded')->and($list['mode'])->toBe('test')->and($list['published_at'])->toBeNull();
        // And the database refuses to call it published.
        expect(fn () => asOwner(fn () => DB::transaction(fn () => Publication::query()->whereKey($id)->update(['status' => 'published']))))->toThrow(QueryException::class);
    });

    it('stays in test mode for a connected account whose app is not approved', function (): void {
        $acct = p6Account($this->client, 'tiktok', true);
        asOwner(fn () => PlatformApp::query()->where('app_key', 'tiktok')->update(['review_status' => 'in_review']));
        $res = pubCreate(['format' => 'video', 'media' => [['url' => 'https://cdn.example/v.mp4', 'kind' => 'video']]], $acct->id)->assertCreated();
        pubDecide($res->json('data.publication.approval_id'), 'approve')->assertOk();
        $row = app(PublishPublication::class)->handle($res->json('data.publication.id'));
        expect($row?->status)->toBe('test_recorded')->and($row?->mode_reason)->toBe('app_not_approved');
        Http::assertNothingSent();
    });

    it('records every adapter plan: carousel, reel, story, Facebook photo, TikTok and YouTube', function (): void {
        $cases = [
            ['instagram', ['format' => 'carousel', 'media' => [['url' => 'https://c.example/1.jpg', 'kind' => 'image'], ['url' => 'https://c.example/2.jpg', 'kind' => 'image']]], ['check_limit', 'create_child_1', 'create_child_2', 'create_container', 'publish']],
            ['instagram', ['format' => 'reel', 'media' => [['url' => 'https://c.example/r.mp4', 'kind' => 'video']]], ['check_limit', 'create_container', 'wait_finished', 'publish']],
            ['instagram', ['format' => 'story', 'media' => [['url' => 'https://c.example/s.jpg', 'kind' => 'image']]], ['check_limit', 'create_container', 'publish']],
            ['facebook_page', ['format' => 'photo', 'media' => [['url' => 'https://c.example/p.jpg', 'kind' => 'image']]], ['create_photo_post']],
            ['tiktok', ['format' => 'video', 'media' => [['url' => 'https://c.example/t.mp4', 'kind' => 'video']]], ['init_direct_post', 'fetch_status']],
            ['youtube', ['format' => 'video', 'media' => [['url' => 'https://c.example/y.mp4', 'kind' => 'video']]], ['start_resumable_upload', 'upload_video_bytes']],
        ];
        foreach ($cases as [$platform, $over, $steps]) {
            $res = pubCreate($over + ['scheduled_for' => CarbonImmutable::now()->addHour()->toIso8601String()], p6Account($this->client, $platform)->id)->assertCreated();
            pubDecide($res->json('data.publication.approval_id'), 'approve')->assertOk();
            $row = app(PublishPublication::class)->handle($res->json('data.publication.id'));
            expect($row?->status)->toBe('test_recorded', $platform)->and(collect($row?->would_send)->pluck('step')->all())->toBe($steps);
            if ($platform === 'tiktok') {
                expect($row?->would_send[0]['body']['post_info']['privacy_level'])->toBe('SELF_ONLY');
            }
        }
        Http::assertNothingSent();
    });
});

describe('live adapters against recorded request shapes', function (): void {
    function pubApproved(string $platform = 'instagram', array $over = [], ?string $workItem = null): string
    {
        $t = test();
        $acct = p6Account($t->client, $platform, true);
        $res = pubCreate($over + ($workItem === null ? [] : ['work_item_id' => $workItem]), $acct->id)->assertCreated();
        pubDecide($res->json('data.publication.approval_id'), 'approve')->assertOk();

        return $res->json('data.publication.id');
    }

    it('publishes an Instagram image through the container flow, marks the calendar item done and records publish.completed', function (): void {
        $item = asOwner(fn () => WorkItem::query()->create(['client_id' => $this->client->id, 'kind' => 'graphic', 'stage' => 'publish', 'title' => 'Post', 'status' => 'scheduled', 'scheduled_on' => '2026-11-05', 'created_by' => 'test']));
        $id = pubApproved('instagram', [], $item->id);
        pubFakeInstagram();
        $row = app(PublishPublication::class)->handle($id);
        expect($row?->status)->toBe('published')->and($row?->external_post_id)->toBe('17900000000000001')->and($row?->mode)->toBe('live')->and($row?->container_id)->toBe('container-1');
        $sent = collect(Http::recorded())->map(fn (array $p): HttpRequest => $p[0])->values();
        expect($sent->map(fn (HttpRequest $r): string => $r->method().' '.parse_url($r->url(), PHP_URL_PATH))->all())->toBe([
            'GET /'.config('integrations.graph_version').'/acct-1/content_publishing_limit',
            'POST /'.config('integrations.graph_version').'/acct-1/media',
            'GET /'.config('integrations.graph_version').'/container-1',
            'POST /'.config('integrations.graph_version').'/acct-1/media_publish',
        ]);
        expect($sent[1]->data()['image_url'])->toBe('https://cdn.example/a.jpg')->and($sent[1]->data()['access_token'])->toBe('TOKEN-instagram')->and($sent[3]->data()['creation_id'])->toBe('container-1');
        expect(asOwner(fn () => WorkItem::query()->findOrFail($item->id)->status))->toBe('done')->and(pubEvents('publish.completed'))->toBe(1);
        // Running the job again is a no-op: no second post.
        app(PublishPublication::class)->handle($id);
        expect(collect(Http::recorded())->count())->toBe(4);
    });

    it('publishes a carousel with one child container per item', function (): void {
        $id = pubApproved('instagram', ['format' => 'carousel', 'media' => [['url' => 'https://c.example/1.jpg', 'kind' => 'image'], ['url' => 'https://c.example/2.jpg', 'kind' => 'image']]]);
        pubFakeInstagram();
        expect(app(PublishPublication::class)->handle($id)?->status)->toBe('published');
        $creates = collect(Http::recorded())->filter(fn (array $p): bool => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), '/acct-1/media'))->map(fn (array $p): array => $p[0]->data())->values();
        expect($creates)->toHaveCount(3)->and($creates[0]['is_carousel_item'])->toBe('true')->and($creates[2]['media_type'])->toBe('CAROUSEL')->and($creates[2]['children'])->toBe('container-1,container-1');
    });

    it('does not publish when the Instagram publishing limit is used up', function (): void {
        $id = pubApproved();
        Http::fake(['graph.facebook.com/*/content_publishing_limit*' => Http::response(['data' => [['quota_usage' => 100, 'config' => ['quota_total' => 100]]]])]);
        $row = app(PublishPublication::class)->handle($id);
        expect($row?->status)->toBe('failed')->and($row?->last_error)->toContain('publishing limit')->and(pubEvents('publish.failed'))->toBe(1);
        Http::assertSentCount(1);
    });

    it('retries only transport errors, and a retry resumes from the stored container', function (): void {
        $id = pubApproved();
        Http::fake([
            'graph.facebook.com/*/content_publishing_limit*' => Http::response(['data' => []]),
            'graph.facebook.com/*/acct-1/media' => Http::response(['id' => 'container-1']),
            'graph.facebook.com/*/container-1*' => Http::response(['status_code' => 'FINISHED']),
            'graph.facebook.com/*/acct-1/media_publish' => Http::sequence()->push(['error' => ['message' => 'Temporary']], 503)->push(['id' => 'post-9']),
        ]);
        expect(fn () => app(PublishPublication::class)->handle($id))->toThrow(TransportFailure::class);
        $after = pubRow($id);
        expect($after->status)->toBe('scheduled')->and($after->container_id)->toBe('container-1')->and($after->attempts)->toBe(1);
        expect(app(PublishPublication::class)->handle($id)?->status)->toBe('published');
        $creates = collect(Http::recorded())->filter(fn (array $p): bool => str_ends_with($p[0]->url(), '/acct-1/media'))->count();
        expect($creates)->toBe(1)->and(pubRow($id)->external_post_id)->toBe('post-9')->and(pubRow($id)->attempts)->toBe(2);
    });

    it('does not retry a platform rejection', function (): void {
        $id = pubApproved();
        Http::fake([
            'graph.facebook.com/*/content_publishing_limit*' => Http::response(['data' => []]),
            'graph.facebook.com/*/acct-1/media' => Http::response(['error' => ['message' => 'Invalid image URL']], 400),
        ]);
        $row = app(PublishPublication::class)->handle($id);
        expect($row?->status)->toBe('failed')->and($row?->last_error)->toContain('Invalid image URL')->and($row?->last_error)->not->toContain('TOKEN');
    });

    it('marks the publication failed when transport retries are exhausted', function (): void {
        $id = pubApproved();
        $job = new PublishPublicationJob($id);
        expect($job->tries)->toBe(3)->and($job->backoff)->toBe([30, 120, 600]);
        asOwner(fn () => Publication::query()->whereKey($id)->update(['status' => 'scheduled']));
        $job->failed(new TransportFailure('The platform answered HTTP 503.'));
        expect(pubRow($id)->status)->toBe('failed');
    });

    it('posts to a Facebook Page with the page id and token', function (): void {
        $id = pubApproved('facebook_page', ['format' => 'photo', 'scheduled_for' => CarbonImmutable::now()->addHour()->toIso8601String()]);
        Http::fake(['graph.facebook.com/*/acct-1/photos' => Http::response(['id' => 'photo-1', 'post_id' => 'acct-1_555'])]);
        $row = app(PublishPublication::class)->handle($id);
        expect($row?->status)->toBe('published')->and($row?->external_post_id)->toBe('acct-1_555');
        Http::assertSent(fn (HttpRequest $r): bool => $r['url'] === 'https://cdn.example/a.jpg' && $r['access_token'] === 'TOKEN-facebook_page' && $r['published'] === true);
    });

    it('posts TikTok privately until the app has passed its audit, then publicly', function (): void {
        $media = ['format' => 'video', 'media' => [['url' => 'https://cdn.example/v.mp4', 'kind' => 'video']]];
        $fake = fn () => Http::fake([
            'open.tiktokapis.com/v2/post/publish/video/init/' => Http::response(['data' => ['publish_id' => 'v_pub_1']]),
            'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['data' => ['status' => 'PUBLISH_COMPLETE']]),
        ]);
        $id = pubApproved('tiktok', $media);
        $fake();
        expect(app(PublishPublication::class)->handle($id)?->external_post_id)->toBe('v_pub_1');
        Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/init/') && $r['post_info']['privacy_level'] === 'SELF_ONLY' && $r->hasHeader('Authorization', 'Bearer TOKEN-tiktok'));
        asOwner(fn () => PlatformApp::query()->where('app_key', 'tiktok')->update(['audit_passed' => true]));
        $id2 = pubApproved('tiktok', $media + ['caption' => 'Second']);
        $fake();
        app(PublishPublication::class)->handle($id2);
        Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/init/') && $r['post_info']['privacy_level'] === 'PUBLIC_TO_EVERYONE');
    });

    it('treats a TikTok post that is still processing as a transport retry', function (): void {
        $id = pubApproved('tiktok', ['format' => 'video', 'media' => [['url' => 'https://cdn.example/v.mp4', 'kind' => 'video']]]);
        Http::fake([
            'open.tiktokapis.com/v2/post/publish/video/init/' => Http::response(['data' => ['publish_id' => 'v_pub_2']]),
            'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['data' => ['status' => 'PROCESSING_UPLOAD']]),
        ]);
        expect(fn () => app(PublishPublication::class)->handle($id))->toThrow(TransportFailure::class);
        expect(pubRow($id)->container_id)->toBe('v_pub_2')->and(pubRow($id)->status)->toBe('scheduled');
    });

    it('uploads to YouTube with the resumable protocol and stops at the daily upload quota', function (): void {
        $media = ['format' => 'video', 'media' => [['url' => 'https://cdn.example/y.mp4', 'kind' => 'video']]];
        $id = pubApproved('youtube', $media);
        Http::fake([
            'www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 200, ['Location' => 'https://upload.example/session-1']),
            'cdn.example/y.mp4' => Http::response('VIDEO-BYTES'),
            'upload.example/session-1' => Http::response(['id' => 'yt-123']),
        ]);
        expect(app(PublishPublication::class)->handle($id)?->external_post_id)->toBe('yt-123');
        Http::assertSent(fn (HttpRequest $r): bool => $r->method() === 'PUT' && $r->body() === 'VIDEO-BYTES' && $r->hasHeader('Authorization', 'Bearer TOKEN-youtube'));
        // Five more recorded uploads today fill the 6-upload quota; the seventh is blocked before any call.
        foreach (range(1, 5) as $i) {
            $other = pubApproved('youtube', $media);
            asOwner(fn () => Publication::query()->whereKey($other)->update(['status' => 'published', 'mode' => 'live', 'external_post_id' => "yt-{$i}", 'published_at' => now()]));
        }
        $last = pubApproved('youtube', $media);
        Http::fake();
        $row = app(PublishPublication::class)->handle($last);
        expect($row?->status)->toBe('blocked')->and($row?->last_error)->toBe('quota');
        Http::assertNothingSent();
    });
});

describe('the scheduler command', function (): void {
    it('dispatches only due scheduled publications', function (): void {
        Queue::fake();
        $policy = pubPolicy(['platforms' => ['instagram'], 'max_per_day' => 5]);
        $due = pubCreate()->assertCreated()->json('data.publication.id');
        $later = pubCreate(['scheduled_for' => CarbonImmutable::now()->addDays(2)->toIso8601String()])->assertCreated()->json('data.publication.id');
        $pending = pubCreate(['format' => 'video', 'media' => [['url' => 'https://cdn.example/v.mp4', 'kind' => 'video']]], p6Account($this->client, 'tiktok')->id)->assertCreated();
        expect($pending->json('data.publication.status'))->toBe('pending_approval')->and($policy)->not->toBe('');
        $this->travel(4)->hours();
        $this->artisan('orbit:publish:due')->assertSuccessful();
        Queue::assertPushed(PublishPublicationJob::class, fn (PublishPublicationJob $j): bool => $j->publicationId === $due);
        Queue::assertNotPushed(PublishPublicationJob::class, fn (PublishPublicationJob $j): bool => in_array($j->publicationId, [$later, $pending->json('data.publication.id')], true));
    });
});

describe('isolation', function (): void {
    it('keeps publications out of another client, by row-level security', function (): void {
        pubCreate()->assertCreated();
        $other = makeClient('Another');
        app(DatabaseScope::class)->runAsClient(ClientId::fromString($other->id), function (): void {
            expect(Publication::query()->count())->toBe(0)->and(ConnectedAccount::query()->count())->toBe(0);
        });
    });
});

it('re-checks the emergency stop right before the final publish call and sends nothing when it flips mid-sequence (p8.security M2)', function (): void {
    $acct = p6Account($this->client, 'instagram', true);
    $res = pubCreate([], $acct->id)->assertCreated();
    pubDecide($res->json('data.publication.approval_id'), 'approve')->assertOk();
    $id = $res->json('data.publication.id');
    $armed = true;
    Http::fake([
        'graph.facebook.com/*/content_publishing_limit*' => Http::response(['data' => [['quota_usage' => 3, 'config' => ['quota_total' => 100]]]]),
        'graph.facebook.com/*/acct-1/media' => Http::response(['id' => 'container-1']),
        // The owner presses the stop while the container is being processed.
        'graph.facebook.com/*/container-1*' => function () use (&$armed) {
            if ($armed) {
                asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));
            }

            return Http::response(['status_code' => 'FINISHED']);
        },
        'graph.facebook.com/*/acct-1/media_publish' => Http::response(['id' => '17900000000000001']),
    ]);
    expect(app(PublishPublication::class)->handle($id)?->status)->toBe('scheduled');
    Http::assertNotSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/media_publish'));
    expect(asOwner(fn () => Publication::query()->findOrFail($id))->container_id)->toBe('container-1');
    // After the resume the stored container is reused and the post goes out once.
    $armed = false;
    asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => false]]));
    expect(app(PublishPublication::class)->handle($id)?->status)->toBe('published');
});

it('does not send a post whose artifact is no longer approved, even with an approved approval row (p8.security M10)', function (): void {
    $acct = p6Account($this->client, 'instagram', true);
    $res = pubCreate([], $acct->id)->assertCreated();
    pubDecide($res->json('data.publication.approval_id'), 'approve')->assertOk();
    $id = $res->json('data.publication.id');
    $rejected = p6Artifact($this->client, $this->owner, 'm10-rejected', 'graphic', 'rejected');
    asOwner(fn () => DB::table('publications')->where('id', $id)->update(['artifact_id' => $rejected]));
    Http::fake();
    expect(app(PublishPublication::class)->handle($id)?->status)->toBe('blocked');
    expect(asOwner(fn () => Publication::query()->findOrFail($id))->last_error)->toBe('artifact_not_approved');
    Http::assertNothingSent();
});
