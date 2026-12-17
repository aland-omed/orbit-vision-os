<?php

declare(strict_types=1);

namespace App\Modules\Radar\Application;

use App\Modules\Knowledge\Infrastructure\Occasion;
use App\Modules\Radar\Domain\NewsFeed;
use App\Modules\Radar\Infrastructure\Opportunity;
use App\Modules\Workflows\Infrastructure\WorkflowRun;

/**
 * What each radar source contributed for a client and week, stated plainly (rule 8): a source that
 * cannot run is `not_available` with the reason, never silently empty.
 */
final readonly class RadarCoverage
{
    public function __construct(private NewsFeed $feed) {}

    /** @return array<string, array{state: string, reason: string|null}> */
    public function for(string $clientId, string $week, string $locale): array
    {
        $t = fn (string $key): string => (string) __('intel.coverage.'.$key, [], $locale);
        $ok = ['state' => 'ok', 'reason' => null];
        $na = fn (string $reason): array => ['state' => 'not_available', 'reason' => $t($reason)];

        $run = WorkflowRun::query()->where('idempotency_key', StartWeeklyRadar::idempotencyKey($clientId, $week))->first();
        $feed = $this->feed->status();

        return [
            'occasion_registry' => Occasion::query()->exists() ? $ok : $na('reason_empty_registry'),
            'news_rss' => $feed['state'] === 'ok' ? $ok : ['state' => 'not_available', 'reason' => $feed['reason']],
            'human_capture' => Opportunity::query()->where('client_id', $clientId)->where('iso_week', $week)->where('kind', 'human_capture')->exists() ? $ok : $na('reason_human_capture'),
            'model_scan' => $run !== null && $run->status === 'completed' ? $ok : $na('reason_model_scan'),
            'keyword_planner' => $na('reason_keyword_planner'),
            'web_search' => $na('reason_web_search'),
        ];
    }
}
