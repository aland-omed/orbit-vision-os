<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Metrics\Application\IngestInsights;
use App\Modules\Metrics\Domain\BaselineMath;
use App\Modules\Metrics\Domain\InsightsParser;
use App\Modules\Metrics\Domain\InsightsSource;
use App\Modules\Metrics\Domain\InsightWindow;
use App\Modules\Metrics\Infrastructure\FixtureInsightsSource;
use App\Modules\Metrics\Infrastructure\IngestInsightsJob;
use App\Modules\Metrics\Infrastructure\MetaInsightsSource;
use App\Modules\Metrics\Infrastructure\MetricAnomaly;
use App\Modules\Metrics\Infrastructure\MetricBaseline;
use App\Modules\Metrics\Infrastructure\PublicationMetric;
use App\Modules\Publishing\Domain\PlatformRejected;
use App\Modules\Publishing\Infrastructure\Publication;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/phase6.php';

describe('baseline math', function (): void {
    it('computes the mean and the sample standard deviation', function (): void {
        $v = [2, 4, 4, 4, 5, 5, 7, 9];
        expect(BaselineMath::mean($v))->toBe(5.0)
            ->and(BaselineMath::stddev($v))->toEqualWithDelta(2.13809, 0.00001)
            ->and(BaselineMath::stddev([5]))->toBe(0.0)
            ->and(BaselineMath::stddev([]))->toBe(0.0)
            ->and(BaselineMath::mean([]))->toBe(0.0);
    });

    it('computes z-scores and refuses one without spread', function (): void {
        expect(BaselineMath::zScore(9.0, 5.0, 2.0))->toBe(2.0)
            ->and(BaselineMath::zScore(1.0, 5.0, 2.0))->toBe(-2.0)
            ->and(BaselineMath::zScore(9.0, 5.0, 0.0))->toBeNull();
    });

    it('flags an anomaly only with at least 5 other samples and |z| >= 2', function (): void {
        $five = [100, 102, 98, 101, 99];
        expect(BaselineMath::anomaly(200, array_slice($five, 0, 4)))->toBeNull('four samples are too few')
            ->and(BaselineMath::anomaly(200, $five)['direction'])->toBe('above')
            ->and(BaselineMath::anomaly(200, $five)['n'])->toBe(5)
            ->and(BaselineMath::anomaly(10, $five)['direction'])->toBe('below')
            ->and(BaselineMath::anomaly(101.5, $five))->toBeNull('inside two deviations')
            ->and(BaselineMath::anomaly(200, [100, 100, 100, 100, 100]))->toBeNull('no spread');
        // Exactly at the threshold: mean 100, sd 1.5811388 -> value 103.1622777 has z = 2.
        $at = BaselineMath::anomaly(100 + 2 * BaselineMath::stddev($five), $five);
        expect($at)->not->toBeNull()->and($at['z'])->toEqualWithDelta(2.0, 1e-9);
    });
});

describe('windows', function (): void {
    it('are +1, +3, +7 and +28 days for posts and 22 hours for stories', function (): void {
        $t = CarbonImmutable::parse('2026-11-01 10:00:00');
        expect(InsightWindow::D1->dueAt($t)->toDateTimeString())->toBe('2026-11-02 10:00:00')
            ->and(InsightWindow::D3->dueAt($t)->toDateString())->toBe('2026-11-04')
            ->and(InsightWindow::D7->dueAt($t)->toDateString())->toBe('2026-11-08')
            ->and(InsightWindow::D28->dueAt($t)->toDateString())->toBe('2026-11-29')
            ->and(InsightWindow::Story24h->dueAt($t)->toDateTimeString())->toBe('2026-11-02 08:00:00')
            ->and(array_map(fn (InsightWindow $w): string => $w->value, InsightWindow::forFormat('story')))->toBe(['story_24h'])
            ->and(count(InsightWindow::forFormat('reel')))->toBe(4);
    });

    it('parses a Graph insights response into numbers and ignores non-numeric rows', function (): void {
        expect(InsightsParser::parse(['data' => [
            ['name' => 'reach', 'values' => [['value' => 1203]]], ['name' => 'saved', 'values' => [['value' => 12]]],
            ['name' => 'breakdown', 'values' => [['value' => ['a' => 1]]]], ['name' => 'views', 'total_value' => ['value' => 77.5]],
        ]]))->toBe(['reach' => 1203.0, 'saved' => 12.0, 'views' => 77.5])->and(InsightsParser::parse(['data' => 'bad']))->toBe([]);
    });
});

describe('ingestion', function (): void {
    beforeEach(function (): void {
        Http::preventStrayRequests();
        $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
        $this->client = makeClient('Metrics client');
        $this->account = p6Account($this->client, 'instagram', true);
        $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
    });

    /** A source that returns chosen reach numbers per publication. */
    function metricsSource(array $reach, string $label = 'live'): InsightsSource
    {
        return new class($reach, $label) implements InsightsSource
        {
            /** @param array<string, float> $reach */
            public function __construct(private array $reach, private string $label) {}

            public function label(): string
            {
                return $this->label;
            }

            public function fetch(Publication $publication, InsightWindow $window): array
            {
                return ['reach' => $this->reach[$publication->id] ?? 100.0, 'likes' => 10.0];
            }
        };
    }

    it('reads a live Instagram window from a recorded response and stores it once', function (): void {
        $post = p6Publication($this->client, $this->owner, $this->account, 'published', 'image', CarbonImmutable::now()->subDays(2));
        Http::fake(["graph.facebook.com/*/{$post->external_post_id}/insights*" => Http::response(['data' => [
            ['name' => 'reach', 'period' => 'lifetime', 'values' => [['value' => 1203]], 'id' => 'x/reach/lifetime'],
            ['name' => 'likes', 'period' => 'lifetime', 'values' => [['value' => 87]], 'id' => 'x/likes/lifetime'],
        ]])]);
        $source = app(MetaInsightsSource::class);
        expect(app(IngestInsights::class)->handle($post, InsightWindow::D1, $source))->toBeTrue()
            ->and(app(IngestInsights::class)->handle($post, InsightWindow::D1, $source))->toBeFalse();
        $row = asOwner(fn () => PublicationMetric::query()->sole());
        expect($row->metrics)->toEqual(['reach' => 1203, 'likes' => 87])->and($row->source)->toBe('live')->and($row->window)->toBe('d1');
        Http::assertSentCount(1);
        Http::assertSent(fn ($r): bool => $r['metric'] === 'reach,likes,comments,shares,saved,total_interactions' && $r['access_token'] === 'TOKEN-instagram');
    });

    it('does not read insights for a test-mode post: nothing was published', function (): void {
        $post = p6Publication($this->client, $this->owner, p6Account($this->client, 'instagram'), 'test_recorded');
        expect(fn () => app(IngestInsights::class)->handle($post, InsightWindow::D1, app(MetaInsightsSource::class)))->toThrow(PlatformRejected::class);
        Http::assertNothingSent();
        expect(asOwner(fn () => PublicationMetric::query()->count()))->toBe(0);
    });

    it('computes baselines in code and flags the one post that deviates, keeping fixtures apart from live', function (): void {
        $posts = [];
        foreach ([100.0, 104.0, 98.0, 101.0, 99.0, 102.0] as $reach) {
            $posts[] = p6Publication($this->client, $this->owner, $this->account);
        }
        $outlier = p6Publication($this->client, $this->owner, $this->account);
        $values = [];
        foreach ($posts as $i => $p) {
            $values[$p->id] = [100.0, 104.0, 98.0, 101.0, 99.0, 102.0][$i];
        }
        $values[$outlier->id] = 400.0;
        $source = metricsSource($values);
        foreach ([...$posts, $outlier] as $p) {
            app(IngestInsights::class)->handle($p, InsightWindow::D1, $source);
        }
        $b = asOwner(fn () => MetricBaseline::query()->where('metric', 'reach')->where('source', 'live')->sole());
        $all = array_values($values);
        expect($b->sample_size)->toBe(7)->and((float) $b->mean)->toEqualWithDelta(BaselineMath::mean($all), 1e-5)->and((float) $b->stddev)->toEqualWithDelta(BaselineMath::stddev($all), 1e-5);
        $anomalies = asOwner(fn () => MetricAnomaly::query()->get());
        expect($anomalies)->toHaveCount(1)->and($anomalies[0]->publication_id)->toBe($outlier->id)->and($anomalies[0]->direction)->toBe('above')
            ->and($anomalies[0]->sample_size)->toBe(6)->and($anomalies[0]->metric)->toBe('reach');
        // likes are constant: no spread, so no anomaly and a zero deviation.
        expect((float) asOwner(fn () => MetricBaseline::query()->where('metric', 'likes')->sole())->stddev)->toBe(0.0);
        // A fixture row of the same group never touches the live baseline.
        app(IngestInsights::class)->handle($posts[0], InsightWindow::D3, metricsSource([$posts[0]->id => 5.0], 'recorded_fixture'));
        expect(asOwner(fn () => MetricBaseline::query()->where('metric', 'reach')->where('window', 'd3')->where('source', 'recorded_fixture')->sole()->sample_size))->toBe(1)
            ->and(asOwner(fn () => MetricBaseline::query()->where('metric', 'reach')->where('window', 'd1')->where('source', 'live')->sole()->sample_size))->toBe(7);
    });

    it('flags nothing with fewer than five other posts', function (): void {
        $posts = [];
        $values = [];
        foreach ([100.0, 101.0, 99.0, 100.0] as $reach) {
            $p = p6Publication($this->client, $this->owner, $this->account);
            $values[$p->id] = $reach;
            $posts[] = $p;
        }
        $out = p6Publication($this->client, $this->owner, $this->account);
        $values[$out->id] = 900.0;
        $source = metricsSource($values);
        foreach ([...$posts, $out] as $p) {
            app(IngestInsights::class)->handle($p, InsightWindow::D1, $source);
        }
        expect(asOwner(fn () => MetricAnomaly::query()->count()))->toBe(0);
    });

    it('dispatches only the windows that are due for really published posts', function (): void {
        Queue::fake();
        $old = p6Publication($this->client, $this->owner, $this->account, 'published', 'image', CarbonImmutable::now()->subDays(4));
        $story = p6Publication($this->client, $this->owner, $this->account, 'published', 'story', CarbonImmutable::now()->subHours(23));
        $young = p6Publication($this->client, $this->owner, $this->account, 'published', 'image', CarbonImmutable::now()->subHours(3));
        p6Publication($this->client, $this->owner, p6Account($this->client, 'instagram'), 'test_recorded', 'image', CarbonImmutable::now()->subDays(10));
        $this->artisan('orbit:metrics:ingest-due')->assertSuccessful();
        Queue::assertPushed(IngestInsightsJob::class, 3);
        Queue::assertPushed(IngestInsightsJob::class, fn (IngestInsightsJob $j): bool => $j->publicationId === $old->id && in_array($j->window, ['d1', 'd3'], true));
        Queue::assertPushed(IngestInsightsJob::class, fn (IngestInsightsJob $j): bool => $j->publicationId === $story->id && $j->window === 'story_24h');
        Queue::assertNotPushed(IngestInsightsJob::class, fn (IngestInsightsJob $j): bool => $j->publicationId === $young->id);
    });

    it('loads recorded fixtures, labels every row and serves them with the analytics notice', function (): void {
        $acct = p6Account($this->client, 'instagram');
        foreach (range(1, 6) as $i) {
            p6Publication($this->client, $this->owner, $acct, 'test_recorded');
        }
        $this->artisan('orbit:metrics:load-fixture', ['client' => $this->client->id])->assertSuccessful();
        expect(asOwner(fn () => PublicationMetric::query()->count()))->toBe(24)->and(asOwner(fn () => PublicationMetric::query()->where('source', '<>', 'recorded_fixture')->count()))->toBe(0);
        // Idempotent.
        $this->artisan('orbit:metrics:load-fixture', ['client' => $this->client->id])->assertSuccessful();
        expect(asOwner(fn () => PublicationMetric::query()->count()))->toBe(24);
        $res = $this->getJson("/api/v1/clients/{$this->client->id}/analytics?platform=instagram&metric=reach")->assertOk();
        expect($res->json('data.sources.recorded_fixture'))->toBe(24)->and($res->json('data.sources.live'))->toBe(0)->and($res->json('data.notice'))->toContain('not real performance')
            ->and(collect($res->json('data.series'))->pluck('source')->unique()->all())->toBe(['recorded_fixture'])
            ->and(collect($res->json('data.series'))->pluck('metric')->unique()->all())->toBe(['reach'])
            ->and(collect($res->json('data.baselines'))->firstWhere('window', 'd7')['sample_size'])->toBe(6)
            ->and(collect($res->json('data.baselines'))->firstWhere('window', 'd7')['reliable'])->toBeTrue();
        // Fixture values come from the recorded response parser.
        $one = asOwner(fn () => Publication::query()->firstOrFail());
        expect(app(FixtureInsightsSource::class)->fetch($one, InsightWindow::D1))->toHaveKey('reach');
    });

    it('keeps another client\'s analytics out', function (): void {
        $other = makeClient('Other metrics client');
        $acct = p6Account($other, 'instagram');
        p6Publication($other, $this->owner, $acct, 'test_recorded');
        $this->artisan('orbit:metrics:load-fixture', ['client' => $other->id])->assertSuccessful();
        $res = $this->getJson("/api/v1/clients/{$this->client->id}/analytics")->assertOk();
        expect($res->json('data.series'))->toBe([])->and($res->json('data.sources.recorded_fixture'))->toBe(0);
    });
});
