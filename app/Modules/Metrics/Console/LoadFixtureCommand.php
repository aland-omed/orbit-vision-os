<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Console;

use App\Modules\Metrics\Application\IngestInsights;
use App\Modules\Metrics\Domain\InsightWindow;
use App\Modules\Metrics\Infrastructure\FixtureInsightsSource;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Console\Command;

/**
 * `orbit:metrics:load-fixture {client}`: stores recorded sample insights for the client's
 * publications, labelled `recorded_fixture`. They are not real performance; the API, the Analytics
 * page and reports say so wherever they appear.
 */
final class LoadFixtureCommand extends Command
{
    protected $signature = 'orbit:metrics:load-fixture {client : client id}';

    protected $description = 'Load recorded sample insights (labelled recorded_fixture, not real performance) for a client.';

    public function handle(DatabaseScope $scope, IngestInsights $ingest, FixtureInsightsSource $source): int
    {
        $stored = 0;
        $scope->runAsOwner(function () use ($ingest, $source, &$stored): void {
            $posts = Publication::query()->where('client_id', (string) $this->argument('client'))->whereNotIn('status', ['cancelled', 'pending_approval'])->whereIn('platform', ['instagram', 'facebook_page'])->get();
            foreach ($posts as $post) {
                foreach (InsightWindow::forFormat($post->format) as $window) {
                    $stored += $ingest->handle($post, $window, $source) ? 1 : 0;
                }
            }
        });
        $this->warn("{$stored} window(s) stored from RECORDED FIXTURES (not real performance).");

        return self::SUCCESS;
    }
}
