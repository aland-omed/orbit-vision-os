<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Infrastructure\Occasion;
use App\Modules\Radar\Application\IngestRadar;
use App\Modules\Radar\Application\StartWeeklyRadar;
use App\Modules\Radar\Domain\FeedItem;
use App\Modules\Radar\Domain\NewsFeed;
use App\Modules\Radar\Infrastructure\Opportunity;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\CatchUpSchedules;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** A feed whose items and state the test controls. */
final class StubFeed implements NewsFeed
{
    /** @param list<FeedItem> $items */
    public function __construct(private readonly array $items = [], private readonly bool $ok = true) {}

    public function status(): array
    {
        return $this->ok ? ['state' => 'ok', 'reason' => null] : ['state' => 'not_available', 'reason' => 'stub'];
    }

    public function items(int $limit): array
    {
        return $this->items;
    }
}

beforeEach(function (): void {
    config(['app.schedule_timezone' => 'UTC']);
    CarbonImmutable::setTestNow('2026-11-02 06:00:00'); // Monday, ISO week 2026-W45
    app()->instance(NewsFeed::class, new StubFeed([new FeedItem('Kurdistan retail week', 'https://www.kurdistan24.net/en/story/9', '2026-11-01T08:00:00Z')]));
    app(LoadWorkflowDefinitions::class)->handle();
    Cache::flush();
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create(['name' => 'Owner']));
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
});

afterEach(fn () => CarbonImmutable::setTestNow());

function rdClient(string $name, string $sector = 'retail'): Client
{
    return asOwner(fn () => Client::factory()->create(['name' => $name, 'sector' => $sector]));
}

/** Marks a started weekly_radar run completed with the given scan and classify outputs, and records fetches. */
function rdComplete(WorkflowRun $run, array $signals, array $classifications, array $fetched = []): void
{
    asOwner(function () use ($run, $signals, $classifications, $fetched): void {
        foreach ($fetched as $i => $url) {
            $step = RunStep::query()->where('run_id', $run->id)->where('key', 'scan')->firstOrFail();
            DB::table('research_sources')->insert([
                'id' => (string) Str::uuid7(), 'client_id' => $run->client_id, 'run_id' => $run->id, 'step_id' => $step->id, 'url' => $url, 'final_url' => $url,
                'host' => parse_url($url, PHP_URL_HOST), 'fetched_at' => '2026-11-02 05:30:00+00', 'http_status' => 200, 'content_type' => 'text/html',
                'content_hash' => hash('sha256', $url), 'byte_length' => 100, 'truncated' => false, 'trust_tier' => str_contains($url, 'gov.krd') ? 'official' : 'press',
                'idempotency_key' => hash('sha256', $url.$run->id.$i), 'request_hash' => hash('sha256', 'r'.$url),
            ]);
        }
        $envelope = fn (array $out): string => json_encode(['summary_for_next_role' => 's', 'output' => $out, 'evidence' => [], 'confidence' => 'medium', 'open_questions' => [], 'requests' => []]);
        DB::table('run_steps')->where('run_id', $run->id)->where('key', 'scan')->update(['status' => 'completed', 'output' => $envelope(['signals' => $signals, 'coverage' => 'ok'])]);
        DB::table('run_steps')->where('run_id', $run->id)->where('key', 'classify')->update(['status' => 'completed', 'output' => $envelope(['classifications' => $classifications])]);
        DB::table('workflow_runs')->where('id', $run->id)->update(['status' => 'completed']);
    });
}

function rdSignal(string $headline, array $sources, ?int $lead = 20, string $kind = 'news'): array
{
    return ['headline' => $headline, 'summary' => "About {$headline}", 'kind' => $kind, 'lead_time_days' => $lead, 'sources' => $sources];
}

function rdRun(Client $client, string $week = '2026-W45'): WorkflowRun
{
    return asOwner(fn () => WorkflowRun::query()->where('idempotency_key', "radar:{$client->id}:{$week}")->firstOrFail());
}

describe('weekly start', function (): void {
    it('starts one run per active client with the week in the key and the feed in the trigger', function (): void {
        $a = rdClient('Shop A');
        $b = rdClient('Cafe B', 'hospitality');
        asOwner(fn () => Client::factory()->create(['name' => 'Paused', 'sector' => 'retail', 'status' => 'paused']));
        $report = app(StartWeeklyRadar::class)->start(CarbonImmutable::now());
        expect($report['week'])->toBe('2026-W45')->and($report['started'])->toHaveCount(2)->and($report['deferred'])->toBe([]);
        $run = rdRun($a);
        expect($run->definition_key)->toBe('weekly_radar')->and($run->trigger['sector'])->toBe('retail')->and($run->trigger['feed_items'][0]['title'])->toBe('Kurdistan retail week');
        expect(rdRun($b)->trigger['sector'])->toBe('hospitality');
    });

    it('is idempotent per ISO week and a missed week catches up exactly once', function (): void {
        rdClient('Shop A');
        config(['orbit.schedules' => [['key' => 'radar.weekly', 'cron' => '0 6 * * 1', 'job' => StartWeeklyRadar::class, 'enabled' => true]]]);
        // The scheduler last beat on Monday W44; the Mac slept for a week and wakes on Wednesday W45.
        DB::table('system_flags')->updateOrInsert(['key' => CatchUpSchedules::HEARTBEAT_KEY], ['value' => json_encode(['at' => '2026-10-26T06:30:00Z']), 'updated_at' => now()]);
        $heartbeat = DB::table('system_flags')->where('key', CatchUpSchedules::HEARTBEAT_KEY)->first();
        expect($heartbeat)->not->toBeNull();

        $first = app(CatchUpSchedules::class)->handle(CarbonImmutable::parse('2026-11-04 10:00:00'));
        $second = app(CatchUpSchedules::class)->handle(CarbonImmutable::parse('2026-11-04 10:05:00'));
        expect($first[0]['ran'])->not->toBeNull()->and($second[0]['ran'])->toBeNull();
        expect(asOwner(fn () => WorkflowRun::query()->where('definition_key', 'weekly_radar')->count()))->toBe(1);

        // Delivered twice for the same occurrence, or by hand: still one run for the week.
        app(StartWeeklyRadar::class)->handle(CarbonImmutable::parse('2026-11-02 06:00:00'));
        app(StartWeeklyRadar::class)->handle(CarbonImmutable::parse('2026-11-04 10:00:00'));
        expect(asOwner(fn () => WorkflowRun::query()->where('definition_key', 'weekly_radar')->count()))->toBe(1);
    });

    it('reserves the sector cap and reports the clients it defers instead of dropping them', function (): void {
        foreach (['A', 'B', 'C', 'D'] as $n) {
            rdClient("Shop {$n}");
        }
        $report = app(StartWeeklyRadar::class)->start(CarbonImmutable::now());
        // 1.30 USD per run against a 4.00 USD sector cap: three fit, the fourth waits.
        expect($report['started'])->toHaveCount(3)->and($report['deferred'])->toHaveCount(1);
        $again = app(StartWeeklyRadar::class)->start(CarbonImmutable::now());
        expect($again['started'])->toBe([])->and($again['existing'])->toHaveCount(3)->and($again['deferred'])->toHaveCount(1);
    });

    it('sends no feed items when the feed is not available, and says so in the coverage', function (): void {
        app()->instance(NewsFeed::class, new StubFeed([], false));
        $a = rdClient('Shop A');
        app(StartWeeklyRadar::class)->start(CarbonImmutable::now());
        expect(rdRun($a)->trigger['feed_items'])->toBe([]);
        $cov = $this->getJson("/api/v1/clients/{$a->id}/opportunities")->assertOk()->json('data.coverage');
        expect($cov['news_rss']['state'])->toBe('not_available')->and($cov['keyword_planner']['state'])->toBe('not_available')->and($cov['web_search']['state'])->toBe('not_available')
            ->and($cov['model_scan']['state'])->toBe('not_available')->and($cov['occasion_registry']['state'])->toBe('not_available');
    });
});

describe('ingest', function (): void {
    it('keeps only signals whose sources the run recorded, with the recorded fetch time and tier', function (): void {
        $a = rdClient('Shop A');
        app(StartWeeklyRadar::class)->start(CarbonImmutable::now());
        rdComplete(rdRun($a), [
            rdSignal('Back to school demand', [['url' => 'https://gov.krd/schools', 'fetched_at' => '2030-01-01T00:00:00Z', 'title' => 'Schools']]),
            rdSignal('Invented trend', [['url' => 'https://rudaw.net/never-fetched', 'fetched_at' => '2026-11-02T05:00:00Z']]),
        ], [['signal_index' => 0, 'fit' => 'high', 'reason' => 'Retail audience'], ['signal_index' => 1, 'fit' => 'high', 'reason' => 'x']], ['https://gov.krd/schools']);

        $stats = app(IngestRadar::class)->ingest(CarbonImmutable::now());
        expect($stats['signals'])->toBe(1)->and($stats['unsourced'])->toBe(1);
        $o = $this->getJson("/api/v1/clients/{$a->id}/opportunities")->assertOk()->json('data.opportunities');
        expect($o)->toHaveCount(1)->and($o[0]['title'])->toBe('Back to school demand')->and($o[0]['kind'])->toBe('news');
        // The model's claimed time (2030) is never stored: the recorded fetch (05:30 today) is.
        expect($o[0]['evidence'][0]['fetched_at'])->toBe('2026-11-02T05:30:00Z')->and($o[0]['evidence'][0]['trust_tier'])->toBe('official')
            ->and($o[0]['classification']['fit'])->toBe('high')->and($o[0]['scores']['classified'])->toBeTrue()->and($o[0]['total_score'])->toBeGreaterThan(70);
    });

    it('is idempotent: a second ingest adds nothing', function (): void {
        $a = rdClient('Shop A');
        app(StartWeeklyRadar::class)->start(CarbonImmutable::now());
        rdComplete(rdRun($a), [rdSignal('Signal one', [['url' => 'https://rudaw.net/a', 'fetched_at' => '2026-11-02T05:00:00Z']])], [], ['https://rudaw.net/a']);
        app(IngestRadar::class)->ingest(CarbonImmutable::now());
        $stats = app(IngestRadar::class)->ingest(CarbonImmutable::now());
        expect($stats['signals'])->toBe(0)->and(asOwner(fn () => Opportunity::query()->count()))->toBe(1);
        // Unclassified is labeled, not hidden.
        expect(asOwner(fn () => Opportunity::query()->first()->scores['classified']))->toBeFalse();
    });

    it('adds registry occasions inside the window, tentative ones scored lower, and expires them once past', function (): void {
        $a = rdClient('Shop A');
        asOwner(function (): void {
            Occasion::query()->create(['client_id' => null, 'tier' => 'krg', 'name' => 'Fixed day', 'date_rule' => ['kind' => 'fixed', 'month' => 11, 'day' => 25], 'requires_announcement' => false,
                'source_url' => 'https://gov.krd/h', 'checked_at' => '2026-10-01', 'verified_by' => 'Owner']);
            Occasion::query()->create(['client_id' => null, 'tier' => 'krg', 'name' => 'Announced day', 'date_rule' => ['kind' => 'fixed', 'month' => 11, 'day' => 25], 'requires_announcement' => true,
                'source_url' => 'https://gov.krd/h', 'checked_at' => '2026-10-01', 'verified_by' => 'Owner']);
            Occasion::query()->create(['client_id' => null, 'tier' => 'krg', 'name' => 'Far day', 'date_rule' => ['kind' => 'fixed', 'month' => 6, 'day' => 1], 'requires_announcement' => false,
                'source_url' => 'https://gov.krd/h', 'checked_at' => '2026-10-01', 'verified_by' => 'Owner']);
        });
        expect(app(IngestRadar::class)->ingest(CarbonImmutable::now())['occasions'])->toBe(2);
        $o = collect($this->getJson("/api/v1/clients/{$a->id}/opportunities")->json('data.opportunities'))->keyBy('title');
        expect($o->keys()->sort()->values()->all())->toBe(['Announced day', 'Fixed day'])
            ->and($o['Fixed day']['lead_time_days'])->toBe(23)->and($o['Fixed day']['total_score'])->toBeGreaterThan($o['Announced day']['total_score'])
            ->and($o['Announced day']['summary'])->toContain('Tentative')->and($o['Fixed day']['evidence'][0]['kind'])->toBe('registry');

        CarbonImmutable::setTestNow('2026-11-30 06:00:00');
        $stats = app(IngestRadar::class)->ingest(CarbonImmutable::now());
        expect($stats['expired'])->toBe(2)->and(asOwner(fn () => Opportunity::query()->where('status', 'expired')->count()))->toBe(2);
    });

    it('never gives one client another client\'s occasion or opportunities', function (): void {
        $a = rdClient('Shop A');
        $b = rdClient('Shop B');
        asOwner(fn () => Occasion::query()->create(['client_id' => $a->id, 'tier' => 'client', 'name' => 'A anniversary', 'date_rule' => ['kind' => 'fixed', 'month' => 11, 'day' => 20], 'requires_announcement' => false,
            'source_url' => 'https://gov.krd/h', 'checked_at' => '2026-10-01', 'verified_by' => 'Owner']));
        app(IngestRadar::class)->ingest(CarbonImmutable::now());
        $scope = app(DatabaseScope::class);
        expect($scope->runAsClient(ClientId::fromString($a->id), fn () => Opportunity::query()->count()))->toBe(1)
            ->and($scope->runAsClient(ClientId::fromString($b->id), fn () => Opportunity::query()->count()))->toBe(0);
    });

    it('stores the Monday digest once per client and week, with the top five by score', function (): void {
        $a = rdClient('Shop A');
        app(StartWeeklyRadar::class)->start(CarbonImmutable::now());
        $signals = [];
        $fetched = [];
        foreach (range(1, 7) as $i) {
            $signals[] = rdSignal("Signal {$i}", [['url' => "https://rudaw.net/s{$i}", 'fetched_at' => '2026-11-02T05:00:00Z']], 20);
            $fetched[] = "https://rudaw.net/s{$i}";
        }
        $fits = array_map(fn (int $i): array => ['signal_index' => $i, 'fit' => $i < 5 ? 'high' : 'low', 'reason' => 'r'], range(0, 6));
        rdComplete(rdRun($a), $signals, $fits, $fetched);
        expect(app(IngestRadar::class)->ingest(CarbonImmutable::now())['digests'])->toBe(1);
        expect(app(IngestRadar::class)->ingest(CarbonImmutable::now())['digests'])->toBe(0);
        $d = $this->getJson("/api/v1/clients/{$a->id}/radar/digest")->assertOk()->json('data');
        expect($d['week'])->toBe('2026-W45')->and($d['items'])->toHaveCount(5)->and($d['items'][0]['total_score'])->toBeGreaterThanOrEqual($d['items'][4]['total_score']);
        $this->getJson("/api/v1/clients/{$a->id}/radar/digest?week=2026-W44")->assertNotFound()->assertJsonPath('error.code', 'no_digest');
    });

    it('waits for the run before writing the digest, then writes it after the grace period', function (): void {
        $a = rdClient('Shop A');
        app(StartWeeklyRadar::class)->start(CarbonImmutable::now());
        expect(app(IngestRadar::class)->ingest(CarbonImmutable::now())['digests'])->toBe(0);
        CarbonImmutable::setTestNow('2026-11-04 06:00:00');
        expect(app(IngestRadar::class)->ingest(CarbonImmutable::now())['digests'])->toBe(1);
        expect($this->getJson("/api/v1/clients/{$a->id}/radar/digest")->json('data.items'))->toBe([]);
    });
});

describe('decisions and the database check', function (): void {
    it('lets the owner accept or dismiss once, with a replayable key', function (): void {
        $a = rdClient('Shop A');
        app(StartWeeklyRadar::class)->start(CarbonImmutable::now());
        rdComplete(rdRun($a), [rdSignal('Signal one', [['url' => 'https://rudaw.net/a', 'fetched_at' => '2026-11-02T05:00:00Z']])], [], ['https://rudaw.net/a']);
        app(IngestRadar::class)->ingest(CarbonImmutable::now());
        $id = asOwner(fn () => Opportunity::query()->firstOrFail()->id);
        $url = "/api/v1/clients/{$a->id}/opportunities/{$id}/decision";
        $this->withHeader('Idempotency-Key', 'dec:one-key-1')->postJson($url, ['decision' => 'accept'])->assertOk()->assertJsonPath('data.opportunity.status', 'accepted');
        $this->withHeader('Idempotency-Key', 'dec:one-key-1')->postJson($url, ['decision' => 'accept'])->assertOk();
        $this->withHeader('Idempotency-Key', 'dec:two-key-2')->postJson($url, ['decision' => 'dismiss'])->assertStatus(409)->assertJsonPath('error.code', 'already_decided');
    });

    it('refuses an opportunity without evidence at the database', function (): void {
        $a = rdClient('Shop A');
        expect(fn () => asOwner(fn () => DB::table('opportunities')->insert([
            'id' => (string) Str::uuid7(), 'client_id' => $a->id, 'kind' => 'news', 'title' => 't', 'summary' => 's', 'evidence' => '[]', 'scores' => '{}', 'total_score' => 10,
            'iso_week' => '2026-W45', 'dedupe_key' => 'k', 'created_at' => now(), 'updated_at' => now(),
        ])))->toThrow(QueryException::class);
    });
});

describe('research tasks', function (): void {
    function rtPost(string $url, array $data = [], ?string $key = null): TestResponse
    {
        return test()->withHeader('Idempotency-Key', $key ?? 'rt:'.Str::uuid7())->postJson($url, $data);
    }

    function rtTask(string $sector = 'retail'): string
    {
        return rtPost('/api/v1/research-tasks', ['sector' => $sector, 'title' => 'Walk the bazaar', 'instructions' => 'Photograph the promotions you see.', 'due_at' => '2026-11-06T12:00:00Z'])->assertCreated()->json('data.task.id');
    }

    it('walks open to captured to closed and creates sourced opportunities for the sector clients only', function (): void {
        Storage::fake('local');
        $retail = rdClient('Shop A');
        $other = rdClient('Cafe B', 'hospitality');
        $id = rtTask();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $shot = $this->withHeader('Idempotency-Key', 'rt:shot-1')->post("/api/v1/research-tasks/{$id}/evidence", ['file' => UploadedFile::fake()->createWithContent('shot.png', $png)])->assertCreated()->json('data.screenshot_key');
        expect($shot)->toStartWith("radar/{$id}/");
        Storage::disk('local')->assertExists($shot);

        $finding = ['headline' => 'Ramadan sale banners up early', 'detail' => 'Three shops started banners.', 'source_url' => 'https://example.com/bazaar', 'observed_on' => '2026-11-02', 'screenshot_key' => $shot];
        rtPost("/api/v1/research-tasks/{$id}/capture", ['findings' => [['screenshot_key' => 'radar/other/x.png'] + $finding], 'minutes_spent' => 15])->assertStatus(422);
        rtPost("/api/v1/research-tasks/{$id}/capture", ['findings' => [['source_url' => 'http://example.com/x'] + $finding], 'minutes_spent' => 15])->assertStatus(422);
        rtPost("/api/v1/research-tasks/{$id}/capture", ['findings' => [['observed_on' => '2027-01-01'] + $finding], 'minutes_spent' => 15])->assertStatus(422);
        rtPost("/api/v1/research-tasks/{$id}/capture", ['findings' => [$finding], 'minutes_spent' => 15])->assertOk()->assertJsonPath('data.task.status', 'captured');
        rtPost("/api/v1/research-tasks/{$id}/capture", ['findings' => [$finding], 'minutes_spent' => 20])->assertStatus(409)->assertJsonPath('error.code', 'already_captured');

        rtPost("/api/v1/research-tasks/{$id}/close")->assertOk()->assertJsonPath('data.opportunities_created', 1)->assertJsonPath('data.task.status', 'closed');
        $o = $this->getJson("/api/v1/clients/{$retail->id}/opportunities")->json('data.opportunities');
        expect($o)->toHaveCount(1)->and($o[0]['kind'])->toBe('human_capture')->and($o[0]['evidence'][0]['kind'])->toBe('human')->and($o[0]['evidence'][0]['screenshot_key'])->toBe($shot)
            ->and($o[0]['evidence'][0]['url'])->toBe('https://example.com/bazaar');
        expect($this->getJson("/api/v1/clients/{$other->id}/opportunities")->json('data.opportunities'))->toBe([]);
        $this->getJson('/api/v1/research-tasks?status=closed')->assertOk()->assertJsonCount(1, 'data.tasks');
    });

    it('cannot close an uncaptured task and rejects a non-image screenshot', function (): void {
        $id = rtTask();
        rtPost("/api/v1/research-tasks/{$id}/close")->assertStatus(409)->assertJsonPath('error.code', 'not_captured');
        $this->withHeader('Idempotency-Key', 'rt:shot-2')->post("/api/v1/research-tasks/{$id}/evidence", ['file' => UploadedFile::fake()->createWithContent('x.png', '<svg onload=alert(1)>')])->assertStatus(422);
    });
});
