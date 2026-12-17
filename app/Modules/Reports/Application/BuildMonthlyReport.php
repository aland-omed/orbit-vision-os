<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Ads\Infrastructure\AdCampaign;
use App\Modules\Ads\Infrastructure\AdChange;
use App\Modules\Metrics\Domain\BaselineMath;
use App\Modules\Metrics\Infrastructure\MetricAnomaly;
use App\Modules\Metrics\Infrastructure\PublicationMetric;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Reports\Infrastructure\Report;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * W12 "metrics snapshot by code" and the narrative built from it. Everything comes from stored
 * rows; nothing is estimated. Test-mode publications are counted as such and never as published,
 * and recorded fixtures are kept apart from live reads and lower the stated confidence.
 * The narrative is deterministic text (`source: deterministic`); an agent narrative is a later step.
 */
final readonly class BuildMonthlyReport
{
    public function __construct(private DatabaseScope $scope) {}

    /** @throws Refusal */
    public function handle(string $clientId, string $month): Report
    {
        if (preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
            throw new Refusal('invalid_month', 'Give the month as YYYY-MM.', 422);
        }
        $start = CarbonImmutable::parse("{$month}-01 00:00:00", 'UTC');
        $end = $start->endOfMonth();

        return $this->scope->runAsOwner(fn (): Report => DB::transaction(function () use ($clientId, $start, $end): Report {
            $existing = Report::query()->where('client_id', $clientId)->where('period_start', $start->toDateString())->lockForUpdate()->first();
            if ($existing instanceof Report && in_array($existing->status, ['pending_approval', 'approved'], true)) {
                return $existing;
            }
            [$snapshot, $sources] = $this->snapshot($clientId, $start, $end);
            $narrative = $this->narrative($snapshot, $sources);
            $values = ['snapshot' => $snapshot, 'narrative' => ['source' => 'deterministic', 'sections' => $narrative['sections']], 'confidence_notes' => $narrative['notes'],
                'data_sources' => $sources, 'status' => 'draft', 'approval_id' => null, 'generated_at' => CarbonImmutable::now()];
            if ($existing instanceof Report) {
                $existing->update($values);

                return $existing;
            }

            return Report::query()->create($values + ['client_id' => $clientId, 'period_start' => $start->toDateString(), 'period_end' => $end->toDateString()]);
        }));
    }

    /** @return array{0: array<string, mixed>, 1: array<string, int>} */
    private function snapshot(string $clientId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $pubs = Publication::query()->where('client_id', $clientId)->where('scheduled_for', '>=', $start)->where('scheduled_for', '<=', $end)->get();
        $byStatus = $pubs->countBy('status')->all();
        $byPlatform = [];
        foreach ($pubs as $p) {
            $byPlatform[$p->platform][$p->status] = ($byPlatform[$p->platform][$p->status] ?? 0) + 1;
        }
        $ids = $pubs->pluck('id')->all();
        $rows = $ids === [] ? collect() : PublicationMetric::query()->where('client_id', $clientId)->whereIn('publication_id', $ids)->get();
        /** @var array<string, array<string, array<string, list<float>>>> $values source => platform => metric => values (best window per post) */
        $values = [];
        $rank = ['d1' => 1, 'story_24h' => 1, 'd3' => 2, 'd7' => 3, 'd28' => 4];
        $best = [];
        foreach ($rows as $r) {
            $k = $r->publication_id.'|'.$r->source;
            if (! isset($best[$k]) || $rank[$r->window] > $rank[$best[$k]->window]) {
                $best[$k] = $r;
            }
        }
        $platformOf = $pubs->pluck('platform', 'id')->all();
        foreach ($best as $r) {
            foreach ($r->metrics as $metric => $v) {
                if (is_numeric($v)) {
                    $values[$r->source][$platformOf[$r->publication_id]][(string) $metric][] = (float) $v;
                }
            }
        }
        $performance = [];
        foreach ($values as $source => $platforms) {
            foreach ($platforms as $platform => $metrics) {
                foreach ($metrics as $metric => $list) {
                    $performance[] = ['source' => $source, 'platform' => $platform, 'metric' => $metric, 'posts' => count($list), 'mean' => round(BaselineMath::mean($list), 2), 'total' => round(array_sum($list), 2)];
                }
            }
        }
        $anomalies = $ids === [] ? 0 : MetricAnomaly::query()->where('client_id', $clientId)->whereIn('publication_id', $ids)->count();
        $campaigns = AdCampaign::query()->where('client_id', $clientId)->get();
        $ads = ['campaigns' => $campaigns->count(), 'spend_30d' => round($campaigns->sum(fn (AdCampaign $c): float => (float) ($c->metrics['spend'] ?? 0)), 2),
            'conversions_30d' => round($campaigns->sum(fn (AdCampaign $c): float => (float) ($c->metrics['conversions'] ?? 0)), 2), 'sources' => $campaigns->pluck('source')->unique()->values()->all(),
            'changes' => AdChange::query()->where('client_id', $clientId)->where('created_at', '>=', $start)->where('created_at', '<=', $end)->get()->countBy('status')->all()];
        $livePosts = $rows->where('source', 'live')->pluck('publication_id')->unique()->count();
        $sources = [
            'publications' => $pubs->count(), 'published_live' => (int) ($byStatus['published'] ?? 0), 'test_mode_publications' => (int) ($byStatus['test_recorded'] ?? 0),
            'metric_rows_live' => $rows->where('source', 'live')->count(), 'metric_rows_fixture' => $rows->where('source', 'recorded_fixture')->count(),
            'live_posts_with_metrics' => $livePosts, 'ad_campaigns_live' => $campaigns->where('source', 'live')->count(), 'ad_campaigns_fixture' => $campaigns->where('source', 'recorded_fixture')->count(),
        ];

        return [['month' => $start->format('Y-m'), 'publications' => ['by_status' => $byStatus, 'by_platform' => $byPlatform], 'performance' => $performance, 'anomalies' => $anomalies, 'ads' => $ads], $sources];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, int>  $s
     * @return array{sections: list<array{key: string, text: string, confidence: string}>, notes: list<string>}
     */
    private function narrative(array $snapshot, array $s): array
    {
        $notes = [];
        $pubText = sprintf('%d publication(s) were scheduled in %s: %d really published, %d recorded in test mode (nothing was posted), %d waiting for approval, %d failed or blocked.',
            $s['publications'], $snapshot['month'], $s['published_live'], $s['test_mode_publications'],
            (int) ($snapshot['publications']['by_status']['pending_approval'] ?? 0), (int) ($snapshot['publications']['by_status']['failed'] ?? 0) + (int) ($snapshot['publications']['by_status']['blocked'] ?? 0));
        if ($s['test_mode_publications'] > 0) {
            $notes[] = "{$s['test_mode_publications']} publication(s) ran in test mode: nothing was posted to a platform, so they carry no performance.";
        }
        if ($s['live_posts_with_metrics'] === 0 && $s['metric_rows_fixture'] === 0) {
            $perfText = 'No performance data has been captured for this month.';
            $perfConf = 'none';
        } elseif ($s['live_posts_with_metrics'] === 0) {
            $perfText = 'The only performance numbers are recorded sample responses, not real results. They are shown for layout and are not used to draw conclusions.';
            $perfConf = 'low';
            $notes[] = "Performance rests on {$s['metric_rows_fixture']} recorded fixture row(s), not on real post insights.";
        } else {
            $perfConf = $s['live_posts_with_metrics'] >= BaselineMath::MIN_SAMPLES ? 'high' : 'medium';
            $perfText = sprintf('Insights were read for %d really published post(s); %d anomal%s flagged against client baselines.', $s['live_posts_with_metrics'], $snapshot['anomalies'], $snapshot['anomalies'] === 1 ? 'y was' : 'ies were');
            if ($perfConf === 'medium') {
                $notes[] = 'Fewer than '.BaselineMath::MIN_SAMPLES.' posts have live insights, so baselines and anomaly flags are not yet reliable.';
            }
        }
        $ads = $snapshot['ads'];
        if ($ads['campaigns'] === 0) {
            $adsText = 'No advertising campaigns have been read for this client.';
            $adsConf = 'none';
        } else {
            $live = $s['ad_campaigns_live'] === $ads['campaigns'];
            $adsText = sprintf('%d campaign(s) read: %.2f spent and %.2f conversions over the last 30 days%s.', $ads['campaigns'], $ads['spend_30d'], $ads['conversions_30d'], $live ? '' : ' (includes recorded sample data, not a live read)');
            $adsConf = $live ? 'medium' : 'low';
            if (! $live) {
                $notes[] = 'Advertising numbers include recorded sample data, not a live read.';
            }
        }
        $notes[] = 'This narrative is written by code from stored data; no model interpreted it.';

        return ['sections' => [
            ['key' => 'publishing', 'text' => $pubText, 'confidence' => 'high'],
            ['key' => 'performance', 'text' => $perfText, 'confidence' => $perfConf],
            ['key' => 'ads', 'text' => $adsText, 'confidence' => $adsConf],
        ], 'notes' => $notes];
    }
}
