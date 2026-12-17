<?php

declare(strict_types=1);

namespace App\Modules\Radar\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Radar\Domain\IsoWeek;
use App\Modules\Radar\Domain\NewsFeed;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Domain\ScheduledJob;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled `radar.weekly` (W10, disabled by default: it starts model runs). One `weekly_radar` run
 * per active client, keyed `radar:{client}:{iso-week}`, so a second delivery, a retry or a catch-up
 * after sleep starts nothing twice. The scan runs under each client's own scope (fetches are recorded
 * per client, rule 5), so the "4 USD per sector" budget is held by reserving each run's budget
 * against the sector cap: clients beyond the cap are reported as deferred, never silently dropped.
 */
final readonly class StartWeeklyRadar implements ScheduledJob
{
    public const DEFINITION = 'weekly_radar';

    public function __construct(private DatabaseScope $scope, private StartWorkflowRun $start, private WorkflowDefinitions $definitions, private NewsFeed $feed, private EmergencyStop $stop) {}

    public function handle(CarbonImmutable $occurrence): void
    {
        $report = $this->start($occurrence);
        if ($report['deferred'] !== []) {
            Log::warning('weekly radar deferred clients: the sector cap is reached', ['iso_week' => $report['week'], 'deferred' => $report['deferred']]);
        }
    }

    public static function idempotencyKey(string $clientId, string $week): string
    {
        return "radar:{$clientId}:{$week}";
    }

    /** @return array{week: string, started: list<string>, existing: list<string>, deferred: list<string>} */
    public function start(CarbonImmutable $occurrence): array
    {
        $week = IsoWeek::of($occurrence);
        $report = ['week' => $week, 'started' => [], 'existing' => [], 'deferred' => []];

        // H2: the radar starts model runs, so the stop applies: an agency pause starts none, a client pause skips that client.
        $paused = $this->stop->activeFor(null) !== null;

        $budget = $this->scope->runAsOwner(fn (): Usd => $this->definitions->latestActive(self::DEFINITION)->budgetUsd);
        $cap = Usd::of((string) config('orbit.radar.sector_cap_usd', '4.00'));
        $feedItems = $this->feedSnapshot($week);

        $clients = $this->scope->runAsOwner(fn () => Client::query()->where('status', 'active')->whereNotNull('sector')->orderBy('created_at')->orderBy('id')->get());
        $reserved = [];
        foreach ($clients as $client) {
            $sector = mb_strtolower(trim((string) $client->sector));
            if ($sector === '') {
                continue;
            }
            if ($paused || $this->stop->activeFor($client->id) !== null) {
                $report['deferred'][] = $client->id;

                continue;
            }
            $key = self::idempotencyKey($client->id, $week);
            $exists = $this->scope->runAsOwner(fn (): bool => WorkflowRun::query()->where('idempotency_key', $key)->exists());
            $reserved[$sector] ??= Usd::zero();
            if (! $exists && $reserved[$sector]->plus($budget)->greaterThan($cap)) {
                $report['deferred'][] = $client->id;

                continue;
            }
            $reserved[$sector] = $reserved[$sector]->plus($budget);
            $this->start->handle(self::DEFINITION, $client, ['kind' => 'radar', 'sector' => $sector, 'iso_week' => $week, 'feed_items' => $feedItems], $key);
            $report[$exists ? 'existing' : 'started'][] = $client->id;
        }

        return $report;
    }

    /**
     * The feed items of the week, fixed for the week so a retried start sends the same trigger. A feed
     * that is not available gives an empty list (and the radar's coverage says so).
     *
     * @return list<array{title: string, link: string, published_at: string|null}>
     */
    private function feedSnapshot(string $week): array
    {
        if ($this->feed->status()['state'] !== 'ok') {
            return [];
        }

        /** @var list<array{title: string, link: string, published_at: string|null}> */
        return Cache::remember("orbit:radar:feed:{$week}", now()->addDays(7), fn (): array => array_map(fn ($i): array => $i->toArray(), $this->feed->items(30)));
    }
}
