<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Console;

use App\Modules\Metrics\Domain\InsightWindow;
use App\Modules\Metrics\Infrastructure\IngestInsightsJob;
use App\Modules\Metrics\Infrastructure\PublicationMetric;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** `orbit:metrics:ingest-due`: dispatches the live windows that are due (+1, +3, +7, +28 days; stories at +22 hours). */
final class IngestDueCommand extends Command
{
    protected $signature = 'orbit:metrics:ingest-due';

    protected $description = 'Dispatch due insights windows for really published posts.';

    public function handle(DatabaseScope $scope): int
    {
        $now = CarbonImmutable::now();
        $count = 0;
        $scope->runAsOwner(function () use ($now, &$count): void {
            $posts = Publication::query()->where('status', 'published')->where('mode', 'live')->whereNotNull('published_at')->where('published_at', '>', $now->subDays(30))->get();
            foreach ($posts as $post) {
                $have = PublicationMetric::query()->where('publication_id', $post->id)->pluck('window')->all();
                foreach (InsightWindow::forFormat($post->format) as $window) {
                    if ($post->published_at !== null && $window->dueAt($post->published_at)->lessThanOrEqualTo($now) && ! in_array($window->value, $have, true)) {
                        IngestInsightsJob::dispatch($post->id, $window->value);
                        $count++;
                    }
                }
            }
        });
        $this->info("{$count} insights window(s) dispatched.");

        return self::SUCCESS;
    }
}
