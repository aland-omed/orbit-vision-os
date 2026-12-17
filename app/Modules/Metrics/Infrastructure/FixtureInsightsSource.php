<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Infrastructure;

use App\Modules\Metrics\Domain\InsightsParser;
use App\Modules\Metrics\Domain\InsightsSource;
use App\Modules\Metrics\Domain\InsightWindow;
use App\Modules\Publishing\Infrastructure\Publication;
use RuntimeException;

/**
 * Recorded sample responses from `database/fixtures/insights/{platform}.json`, in the documented
 * Graph API shape and parsed by the same parser as the live source. The sample for a publication
 * is chosen by its id, so a re-run gives the same numbers. Rows carry `recorded_fixture` and are
 * not real performance.
 */
final readonly class FixtureInsightsSource implements InsightsSource
{
    public function label(): string
    {
        return 'recorded_fixture';
    }

    public function fetch(Publication $publication, InsightWindow $window): array
    {
        $file = base_path("database/fixtures/insights/{$publication->platform}.json");
        if (! is_file($file)) {
            throw new RuntimeException("No recorded insights fixture for {$publication->platform}.");
        }
        $doc = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $samples = is_array($doc) ? ($doc['samples'] ?? []) : [];
        if (! is_array($samples) || $samples === []) {
            throw new RuntimeException('The insights fixture has no samples.');
        }
        $sample = $samples[hexdec(substr(hash('sha256', $publication->id), 0, 8)) % count($samples)];
        $response = $sample[$window->value] ?? null;

        return is_array($response) ? InsightsParser::parse($response) : [];
    }
}
