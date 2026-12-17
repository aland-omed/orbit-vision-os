<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Metrics\Application\IngestInsights;
use App\Modules\Metrics\Domain\InsightsSource;
use App\Modules\Metrics\Domain\InsightWindow;
use App\Modules\Metrics\Infrastructure\FixtureInsightsSource;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Reports\Infrastructure\Report;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../../Support/phase6.php';

beforeEach(function (): void {
    Storage::fake('local');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->client = makeClient('Reports client');
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
    $this->base = "/api/v1/clients/{$this->client->id}";
    $this->when = CarbonImmutable::parse('2026-10-15 10:00:00', 'UTC');
});

function repBuild(string $month = '2026-10'): TestResponse
{
    return test()->withHeader('Idempotency-Key', 'rep:'.Str::uuid7())->postJson(test()->base.'/reports', ['month' => $month]);
}

function repPost(string $path, string $key): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key)->postJson(test()->base.$path);
}

describe('building', function (): void {
    it('counts test-mode posts as test mode, states there is no performance and says why', function (): void {
        $acct = p6Account($this->client, 'instagram');
        p6Publication($this->client, $this->owner, $acct, 'test_recorded', 'image', $this->when);
        p6Publication($this->client, $this->owner, $acct, 'test_recorded', 'image', $this->when->addDay());
        p6Publication($this->client, $this->owner, $acct, 'test_recorded', 'image', CarbonImmutable::parse('2026-09-30 10:00:00', 'UTC'));
        $res = repBuild()->assertCreated();
        $r = $res->json('data.report');
        expect($r['status'])->toBe('draft')->and($r['month'])->toBe('2026-10')->and($r['data_sources']['publications'])->toBe(2)->and($r['data_sources']['published_live'])->toBe(0)
            ->and($r['data_sources']['test_mode_publications'])->toBe(2)->and($r['narrative']['source'])->toBe('deterministic');
        $sections = collect($r['narrative']['sections'])->keyBy('key');
        expect($sections['publishing']['text'])->toContain('0 really published, 2 recorded in test mode (nothing was posted)')->and($sections['performance']['confidence'])->toBe('none')
            ->and($sections['performance']['text'])->toContain('No performance data')->and($sections['ads']['confidence'])->toBe('none')
            ->and(implode(' ', $r['confidence_notes']))->toContain('test mode')->toContain('written by code');
    });

    it('is idempotent per client and month and rebuilds a draft from newer data', function (): void {
        $first = repBuild()->assertCreated()->json('data.report.id');
        p6Publication($this->client, $this->owner, p6Account($this->client, 'instagram'), 'test_recorded', 'image', $this->when);
        $second = repBuild()->json('data.report');
        expect($second['id'])->toBe($first)->and($second['data_sources']['publications'])->toBe(1)->and(asOwner(fn () => Report::query()->count()))->toBe(1);
    });

    it('rejects a bad month', function (): void {
        $this->withHeader('Idempotency-Key', 'rep:bad-month')->postJson($this->base.'/reports', ['month' => '2026-13'])->assertStatus(422);
    });

    it('labels recorded fixtures as low confidence, and live insights as medium until five posts have them', function (): void {
        $acct = p6Account($this->client, 'instagram');
        foreach (range(1, 6) as $i) {
            p6Publication($this->client, $this->owner, $acct, 'test_recorded', 'image', $this->when);
        }
        $this->artisan('orbit:metrics:load-fixture', ['client' => $this->client->id])->assertSuccessful();
        $r = repBuild()->json('data.report');
        $perf = collect($r['narrative']['sections'])->firstWhere('key', 'performance');
        expect($perf['confidence'])->toBe('low')->and($perf['text'])->toContain('recorded sample responses')->and($r['data_sources']['metric_rows_fixture'])->toBe(24)->and($r['data_sources']['metric_rows_live'])->toBe(0)
            ->and(implode(' ', $r['confidence_notes']))->toContain('recorded fixture');
        // Live rows for three really published posts.
        $live = p6Account($this->client, 'facebook_page', true);
        $src = new class implements InsightsSource
        {
            public function label(): string
            {
                return 'live';
            }

            public function fetch(Publication $publication, InsightWindow $window): array
            {
                return ['post_impressions_unique' => 500.0];
            }
        };
        foreach (range(1, 3) as $i) {
            app(IngestInsights::class)->handle(p6Publication($this->client, $this->owner, $live, 'published', 'photo', $this->when), InsightWindow::D7, $src);
        }
        $r = repBuild()->json('data.report');
        $perf = collect($r['narrative']['sections'])->firstWhere('key', 'performance');
        expect($perf['confidence'])->toBe('medium')->and($r['data_sources']['live_posts_with_metrics'])->toBe(3)->and($r['data_sources']['published_live'])->toBe(3)
            ->and(collect($r['snapshot']['performance'])->where('source', 'live')->first())->toMatchArray(['platform' => 'facebook_page', 'metric' => 'post_impressions_unique', 'posts' => 3, 'mean' => 500.0]);
        expect(app(FixtureInsightsSource::class)->label())->toBe('recorded_fixture');
    });

    it('reports ad data with its source', function (): void {
        $conn = p6Account($this->client, 'google_ads', false, '1234567890');
        $id = $this->withHeader('Idempotency-Key', 'acc:rep-ads')->postJson($this->base.'/ads/accounts', ['account_id' => $conn->id, 'external_id' => '1234567890', 'name' => 'Main', 'currency' => 'USD'])->json('data.ad_account.id');
        $this->withHeader('Idempotency-Key', 'read:rep-ads')->postJson($this->base."/ads/{$id}/read")->assertOk();
        $r = repBuild()->json('data.report');
        $ads = collect($r['narrative']['sections'])->firstWhere('key', 'ads');
        expect($ads['confidence'])->toBe('low')->and($ads['text'])->toContain('recorded sample data')->and($r['snapshot']['ads']['spend_30d'])->toEqual(812.5)->and($r['snapshot']['ads']['sources'])->toBe(['recorded_fixture']);
    });
});

describe('approval and client pack', function (): void {
    it('exports a pack only for an approved report and records its hash', function (): void {
        p6Publication($this->client, $this->owner, p6Account($this->client, 'instagram'), 'test_recorded', 'image', $this->when);
        $id = repBuild()->json('data.report.id');
        repPost("/reports/{$id}/pack", 'pack-key-1')->assertStatus(422)->assertJsonPath('error.code', 'report_not_approved');
        $approval = repPost("/reports/{$id}/submit", 'submit-key-1')->assertOk()->json('data.report.approval_id');
        expect(repPost("/reports/{$id}/pack", 'pack-key-2')->status())->toBe(422);
        $this->withHeader('Idempotency-Key', 'dec-report-1')->postJson("/api/v1/approvals/external/{$approval}", ['decision' => 'approve'])->assertOk();
        $res = repPost("/reports/{$id}/pack", 'pack-key-3')->assertOk();
        $dir = "orbit/reports/{$this->client->id}/2026-10";
        expect($res->json('data.report.pack_path'))->toBe($dir)->and($res->json('data.report.status'))->toBe('approved');
        Storage::disk('local')->assertExists(["{$dir}/report.json", "{$dir}/report.html"]);
        expect(Storage::disk('local')->get("{$dir}/report.html"))->toContain('Monthly report 2026-10')->toContain('written by code')
            ->and(hash('sha256', Storage::disk('local')->get("{$dir}/report.json").Storage::disk('local')->get("{$dir}/report.html")))->toBe($res->json('data.report.pack_hash'));
        // An approved report is no longer rebuilt.
        expect(repBuild()->json('data.report.status'))->toBe('approved');
    });

    it('never exports a rejected report', function (): void {
        $id = repBuild()->json('data.report.id');
        $approval = repPost("/reports/{$id}/submit", 'submit-key-2')->json('data.report.approval_id');
        $this->withHeader('Idempotency-Key', 'dec-report-2')->postJson("/api/v1/approvals/external/{$approval}", ['decision' => 'reject'])->assertOk();
        repPost("/reports/{$id}/pack", 'pack-key-4')->assertStatus(422);
        expect(asOwner(fn () => Report::query()->findOrFail($id))->status)->toBe('rejected')->and(Storage::disk('local')->allFiles())->toBe([]);
        // A rejected report can be rebuilt as a new draft.
        expect(repBuild()->json('data.report.status'))->toBe('draft');
    });

    it('keeps reports of another client out', function (): void {
        $other = makeClient('Other reports client');
        $id = repBuild()->json('data.report.id');
        $this->getJson("/api/v1/clients/{$other->id}/reports/{$id}")->assertNotFound();
        expect($this->getJson("/api/v1/clients/{$other->id}/reports")->json('data.reports'))->toBe([])
            ->and(asOwner(fn () => DB::table('reports')->count()))->toBe(1);
    });
});

describe('live', function (): void {
    it('builds the demo client report from real insights', function (): void {
        expect(true)->toBeTrue();
    })->skip('@live: needs a really published demo post with ingested insights (Meta app approval); see docs/evidence/phase-6/p6.reports/SUMMARY.md');
});
