<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Application;

use App\Modules\Metrics\Domain\BaselineMath;
use App\Modules\Metrics\Domain\InsightsSource;
use App\Modules\Metrics\Domain\InsightWindow;
use App\Modules\Metrics\Infrastructure\MetricAnomaly;
use App\Modules\Metrics\Infrastructure\MetricBaseline;
use App\Modules\Metrics\Infrastructure\PublicationMetric;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores one insights window of a publication, then recomputes the baselines of its group and
 * flags the post if it deviates. One row per (publication, window): ingesting twice stores once.
 * Baselines never mix `live` and `recorded_fixture` rows.
 */
final readonly class IngestInsights
{
    public function __construct(private DatabaseScope $scope) {}

    /** @return bool true when a row was stored by this call */
    public function handle(Publication $publication, InsightWindow $window, InsightsSource $source): bool
    {
        $exists = $this->scope->runAsOwner(fn (): bool => PublicationMetric::query()->where('publication_id', $publication->id)->where('window', $window->value)->exists());
        if ($exists) {
            return false;
        }
        $metrics = $source->fetch($publication, $window);
        if ($metrics === []) {
            return false;
        }

        return $this->scope->runAsOwner(fn (): bool => DB::transaction(function () use ($publication, $window, $source, $metrics): bool {
            $inserted = PublicationMetric::query()->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'client_id' => $publication->client_id, 'publication_id' => $publication->id, 'window' => $window->value,
                'captured_at' => CarbonImmutable::now(), 'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR), 'source' => $source->label(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return false;
            }
            $this->refresh($publication, $window, $source->label());

            return true;
        }));
    }

    /** Recomputes the baselines of the group and flags this post's deviations. */
    private function refresh(Publication $publication, InsightWindow $window, string $source): void
    {
        $rows = PublicationMetric::query()
            ->join('publications', 'publications.id', '=', 'publication_metrics.publication_id')
            ->where('publication_metrics.client_id', $publication->client_id)->where('publications.platform', $publication->platform)->where('publications.format', $publication->format)
            ->where('publication_metrics.window', $window->value)->where('publication_metrics.source', $source)
            ->get(['publication_metrics.publication_id', 'publication_metrics.metrics']);
        /** @var array<string, array<string, float>> $byMetric metric => publication id => value */
        $byMetric = [];
        foreach ($rows as $row) {
            foreach ((array) $row->metrics as $name => $value) {
                $byMetric[(string) $name][(string) $row->publication_id] = (float) $value;
            }
        }
        $now = CarbonImmutable::now();
        foreach ($byMetric as $metric => $values) {
            $list = array_values($values);
            MetricBaseline::query()->updateOrCreate(
                ['client_id' => $publication->client_id, 'platform' => $publication->platform, 'format' => $publication->format, 'metric' => $metric, 'window' => $window->value, 'source' => $source],
                ['sample_size' => count($list), 'mean' => BaselineMath::mean($list), 'stddev' => BaselineMath::stddev($list), 'computed_at' => $now],
            );
            if (! isset($values[$publication->id])) {
                continue;
            }
            $others = array_values(array_diff_key($values, [$publication->id => true]));
            $anomaly = BaselineMath::anomaly($values[$publication->id], $others);
            if ($anomaly !== null) {
                MetricAnomaly::query()->updateOrCreate(
                    ['publication_id' => $publication->id, 'metric' => $metric, 'window' => $window->value],
                    ['client_id' => $publication->client_id, 'value' => $values[$publication->id], 'baseline_mean' => $anomaly['mean'], 'baseline_stddev' => $anomaly['stddev'],
                        'z_score' => $anomaly['z'], 'direction' => $anomaly['direction'], 'sample_size' => $anomaly['n'], 'source' => $source, 'flagged_at' => $now],
                );
            }
        }
    }
}
