<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Application;

use App\Modules\Metrics\Domain\BaselineMath;
use App\Modules\Metrics\Infrastructure\MetricAnomaly;
use App\Modules\Metrics\Infrastructure\MetricBaseline;
use App\Modules\Metrics\Infrastructure\PublicationMetric;

/** The Analytics page read: stored series, baselines and anomalies, each labelled with its source. */
final readonly class AnalyticsView
{
    /** @return array<string, mixed> */
    public function handle(string $clientId, ?string $platform, ?string $format, ?string $metric): array
    {
        $rows = PublicationMetric::query()
            ->join('publications', 'publications.id', '=', 'publication_metrics.publication_id')
            ->where('publication_metrics.client_id', $clientId)
            ->when($platform !== null, fn ($q) => $q->where('publications.platform', $platform))
            ->when($format !== null, fn ($q) => $q->where('publications.format', $format))
            ->orderBy('publication_metrics.captured_at')->limit(2000)
            ->get(['publication_metrics.publication_id', 'publication_metrics.window', 'publication_metrics.metrics', 'publication_metrics.source', 'publication_metrics.captured_at', 'publications.platform', 'publications.format', 'publications.published_at']);
        $series = [];
        $sources = ['live' => 0, 'recorded_fixture' => 0];
        foreach ($rows as $row) {
            $sources[(string) $row->source] = ($sources[(string) $row->source] ?? 0) + 1;
            foreach ((array) $row->metrics as $name => $value) {
                if ($metric !== null && $name !== $metric) {
                    continue;
                }
                $series[] = ['publication_id' => $row->publication_id, 'platform' => $row->getAttribute('platform'), 'format' => $row->getAttribute('format'), 'published_at' => $row->getAttribute('published_at') === null ? null : (string) $row->getAttribute('published_at'),
                    'window' => $row->window, 'metric' => (string) $name, 'value' => $value, 'source' => $row->source, 'captured_at' => $row->captured_at->toIso8601String()];
            }
        }
        $baselines = MetricBaseline::query()->where('client_id', $clientId)
            ->when($platform !== null, fn ($q) => $q->where('platform', $platform))->when($format !== null, fn ($q) => $q->where('format', $format))->when($metric !== null, fn ($q) => $q->where('metric', $metric))
            ->orderBy('platform')->orderBy('format')->orderBy('metric')->get()
            ->map(fn (MetricBaseline $b): array => ['platform' => $b->platform, 'format' => $b->format, 'metric' => $b->metric, 'window' => $b->window, 'source' => $b->source,
                'sample_size' => $b->sample_size, 'mean' => (float) $b->mean, 'stddev' => (float) $b->stddev, 'reliable' => $b->sample_size > BaselineMath::MIN_SAMPLES, 'computed_at' => $b->computed_at->toIso8601String()])->all();
        $anomalies = MetricAnomaly::query()->where('client_id', $clientId)->when($metric !== null, fn ($q) => $q->where('metric', $metric))->orderByDesc('flagged_at')->limit(200)->get()
            ->map(fn (MetricAnomaly $a): array => ['publication_id' => $a->publication_id, 'metric' => $a->metric, 'window' => $a->window, 'value' => (float) $a->value, 'z_score' => (float) $a->z_score,
                'direction' => $a->direction, 'sample_size' => $a->sample_size, 'source' => $a->source])->all();

        return ['series' => $series, 'baselines' => $baselines, 'anomalies' => $anomalies, 'sources' => $sources,
            'notice' => $sources['recorded_fixture'] > 0 ? 'Some rows are recorded sample responses, not real performance.' : null];
    }
}
