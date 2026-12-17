<?php

declare(strict_types=1);

namespace App\Modules\Radar\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Occasions\Application\OccasionRegistry;
use App\Modules\Radar\Domain\IsoWeek;
use App\Modules\Radar\Domain\OpportunityScore;
use App\Modules\Radar\Infrastructure\Opportunity;
use App\Modules\Radar\Infrastructure\RadarDigest;
use App\Modules\Research\Infrastructure\ResearchSource;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\ScheduledJob;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Scheduled `radar.ingest` (every 15 minutes, no model spend). Idempotent: every opportunity has a
 * dedupe key unique per client, so running it again, or after a sleep, changes nothing that is
 * already there.
 *
 * 1. Completed `weekly_radar` runs become opportunities. A model signal counts only when it cites a
 *    page this run recorded as fetched (`research_sources`): the stored evidence carries the
 *    recorded fetch time and trust tier, never the model's own claim (rule 6).
 * 2. Registry occasions that fall inside the lead window become opportunities with the registry's
 *    source and check time as evidence. A tentative date stays tentative in the score.
 * 3. Past occasions expire; the Monday digest is stored once per client and week.
 */
final readonly class IngestRadar implements ScheduledJob
{
    /** Registry occasions are surfaced when they fall this many days ahead. */
    public const WINDOW_DAYS = 90;

    public const DIGEST_SIZE = 5;

    public function __construct(private DatabaseScope $scope, private OccasionRegistry $occasions) {}

    public function handle(CarbonImmutable $occurrence): void
    {
        $this->ingest($occurrence);
    }

    /** @return array{signals: int, unsourced: int, occasions: int, expired: int, digests: int} */
    public function ingest(CarbonImmutable $now): array
    {
        return $this->scope->runAsOwner(function () use ($now): array {
            $stats = ['signals' => 0, 'unsourced' => 0, 'occasions' => 0, 'expired' => 0, 'digests' => 0];
            $week = IsoWeek::of($now);

            $runs = WorkflowRun::query()->where('definition_key', StartWeeklyRadar::DEFINITION)->where('status', 'completed')
                ->where('created_at', '>=', $now->subDays(14)->utc()->format('Y-m-d H:i:s.u\Z'))->orderBy('created_at')->get();
            foreach ($runs as $run) {
                $r = $this->ingestRun($run, $now);
                $stats['signals'] += $r['created'];
                $stats['unsourced'] += $r['unsourced'];
            }

            $clients = Client::query()->where('status', 'active')->orderBy('created_at')->get();
            $registry = $this->registryYears($now);
            foreach ($clients as $client) {
                $seen = [];
                $stats['occasions'] += $this->ingestOccasions($client, $registry, $now, $week, $seen);
                $stats['expired'] += $this->expire($client, $seen);
                $stats['digests'] += $this->digest($client, $week, $now) ? 1 : 0;
            }

            return $stats;
        });
    }

    /** @return array{created: int, unsourced: int} */
    private function ingestRun(WorkflowRun $run, CarbonImmutable $now): array
    {
        $out = ['created' => 0, 'unsourced' => 0];
        $scan = $this->stepOutput($run, 'scan');
        $classify = $this->stepOutput($run, 'classify');
        if ($run->client_id === null || ! is_array($scan['signals'] ?? null)) {
            return $out;
        }
        $week = (string) ($run->trigger['iso_week'] ?? IsoWeek::of($now));
        $fits = [];
        foreach ((array) ($classify['classifications'] ?? []) as $c) {
            if (is_array($c) && is_int($c['signal_index'] ?? null) && in_array($c['fit'] ?? null, array_keys(OpportunityScore::FIT), true)) {
                $fits[$c['signal_index']] = ['fit' => $c['fit'], 'reason' => mb_substr((string) ($c['reason'] ?? ''), 0, 500), 'model' => 'claude-haiku-5-5', 'run_id' => $run->id];
            }
        }
        $recorded = ResearchSource::query()->where('run_id', $run->id)->get();

        foreach ($scan['signals'] as $i => $signal) {
            if (! is_array($signal) || ! is_string($signal['headline'] ?? null)) {
                continue;
            }
            $evidence = $this->verifiedEvidence((array) ($signal['sources'] ?? []), $recorded);
            if ($evidence === []) {
                $out['unsourced']++;

                continue;
            }
            $kind = ($signal['kind'] ?? 'news') === 'trend' ? 'trend' : 'news';
            $lead = is_int($signal['lead_time_days'] ?? null) ? $signal['lead_time_days'] : null;
            $classification = $fits[$i] ?? null;
            $score = OpportunityScore::compute($classification['fit'] ?? null, $evidence, $lead, 'claim', $now);
            $key = hash('sha256', 'sig|'.$run->client_id.'|'.$week.'|'.$kind.'|'.mb_strtolower(trim($signal['headline'])));

            $existing = Opportunity::query()->where('client_id', $run->client_id)->where('dedupe_key', $key)->first();
            if ($existing !== null) {
                if ($existing->classification === null && $classification !== null) {
                    $existing->fill(['classification' => $classification, 'scores' => $score['scores'], 'total_score' => $score['total']])->save();
                }

                continue;
            }
            if ($this->insert(['client_id' => $run->client_id, 'kind' => $kind, 'run_id' => $run->id, 'title' => mb_substr($signal['headline'], 0, 300),
                'summary' => mb_substr((string) ($signal['summary'] ?? ''), 0, 2000), 'evidence' => $evidence, 'scores' => $score['scores'], 'classification' => $classification,
                'total_score' => $score['total'], 'lead_time_days' => $lead, 'iso_week' => $week, 'dedupe_key' => $key])) {
                $out['created']++;
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $sources
     * @param  Collection<int, ResearchSource>  $recorded
     * @return list<array<string, mixed>>
     */
    private function verifiedEvidence(array $sources, $recorded): array
    {
        $evidence = [];
        foreach ($sources as $source) {
            $url = is_array($source) && is_string($source['url'] ?? null) ? trim($source['url']) : '';
            $row = $url === '' ? null : $recorded->first(fn (ResearchSource $r): bool => $r->url === $url || $r->final_url === $url);
            if ($row === null) {
                continue;
            }
            $evidence[] = ['kind' => 'web', 'url' => $row->final_url, 'title' => is_string($source['title'] ?? null) ? mb_substr($source['title'], 0, 300) : null,
                'fetched_at' => $row->fetched_at->utc()->toIso8601ZuluString(), 'trust_tier' => $row->trust_tier, 'source_id' => $row->id];
        }

        return $evidence;
    }

    /** @return array<string, mixed> */
    private function stepOutput(WorkflowRun $run, string $key): array
    {
        $step = RunStep::query()->where('run_id', $run->id)->where('key', $key)->where('status', StepStatus::Completed->value)->orderByDesc('attempt')->first();
        $output = $step?->output['output'] ?? null;

        return is_array($output) ? $output : [];
    }

    /** @return list<array<string, mixed>> occasion rows of this year and next, with resolved dates */
    private function registryYears(CarbonImmutable $now): array
    {
        $year = (int) $now->setTimezone(IsoWeek::timezone())->format('Y');

        return [...$this->occasions->list($year, null, $now)['occasions'], ...$this->occasions->list($year + 1, null, $now)['occasions']];
    }

    /**
     * @param  list<array<string, mixed>>  $registry
     * @param  list<string>  $seen
     */
    private function ingestOccasions(Client $client, array $registry, CarbonImmutable $now, string $week, array &$seen): int
    {
        $created = 0;
        $today = $now->setTimezone(IsoWeek::timezone())->startOfDay();
        foreach ($registry as $o) {
            $date = $o['date'];
            if (($o['client_id'] !== null && $o['client_id'] !== $client->id) || ! is_string($date['gregorian'])) {
                continue;
            }
            $on = CarbonImmutable::parse($date['gregorian'], IsoWeek::timezone())->startOfDay();
            $lead = (int) $today->diffInDays($on, false);
            if ($lead < 0 || $lead > self::WINDOW_DAYS) {
                continue;
            }
            $certainty = $date['status'] === 'confirmed' ? 'confirmed' : 'tentative';
            $evidence = [['kind' => 'registry', 'url' => $o['source_url'], 'title' => $o['name'], 'fetched_at' => $o['checked_at'], 'checked_at' => $o['checked_at'], 'trust_tier' => 'official']];
            if (is_array($date['announcement'])) {
                $evidence[] = ['kind' => 'registry', 'url' => $date['announcement']['source_url'], 'title' => $o['name'], 'fetched_at' => CarbonImmutable::parse($date['announcement']['announced_on'], 'UTC')->toIso8601ZuluString(), 'checked_at' => $date['announcement']['announced_on'], 'trust_tier' => 'official'];
            }
            $score = OpportunityScore::compute(null, $evidence, $lead, $certainty, $now);
            $summary = ($certainty === 'confirmed' ? 'Confirmed' : 'Tentative, announced the evening before').": {$date['gregorian']} ({$o['name']}).";
            $key = hash('sha256', 'occ|'.$client->id.'|'.$o['id'].'|'.substr($date['gregorian'], 0, 4));

            $seen[] = $key;
            $existing = Opportunity::query()->where('client_id', $client->id)->where('dedupe_key', $key)->first();
            if ($existing !== null) {
                if ($existing->status === 'new') {
                    $existing->fill(['title' => $o['name'], 'summary' => $summary, 'evidence' => $evidence, 'scores' => $score['scores'], 'total_score' => $score['total'], 'lead_time_days' => $lead])->save();
                }

                continue;
            }
            if ($this->insert(['client_id' => $client->id, 'kind' => 'occasion', 'occasion_id' => $o['id'], 'title' => mb_substr($o['name'], 0, 300), 'summary' => $summary, 'evidence' => $evidence,
                'scores' => $score['scores'], 'total_score' => $score['total'], 'lead_time_days' => $lead, 'iso_week' => $week, 'dedupe_key' => $key])) {
                $created++;
            }
        }

        return $created;
    }

    /** @param list<string> $seen dedupe keys of the occasions still inside the window */
    private function expire(Client $client, array $seen): int
    {
        return Opportunity::query()->where('client_id', $client->id)->where('kind', 'occasion')->where('status', 'new')->whereNotIn('dedupe_key', $seen === [] ? [''] : $seen)
            ->update(['status' => 'expired', 'updated_at' => now()->utc()->format('Y-m-d H:i:s.u\Z')]);
    }

    private function digest(Client $client, string $week, CarbonImmutable $now): bool
    {
        if (RadarDigest::query()->where('client_id', $client->id)->where('iso_week', $week)->exists()) {
            return false;
        }
        $run = WorkflowRun::query()->where('idempotency_key', StartWeeklyRadar::idempotencyKey($client->id, $week))->first();
        $settled = $run !== null && in_array($run->status, ['completed', 'cancelled'], true);
        $grace = $now->greaterThanOrEqualTo(IsoWeek::start($week)->addDays(2));
        if (! $settled && ! $grace) {
            return false;
        }
        $items = Opportunity::query()->where('client_id', $client->id)->where('status', 'new')->where('iso_week', '<=', $week)
            ->orderByDesc('total_score')->orderBy('id')->limit(self::DIGEST_SIZE)->get()
            ->map(fn (Opportunity $o): array => ['opportunity_id' => $o->id, 'title' => $o->title, 'kind' => $o->kind, 'total_score' => (float) $o->total_score])->values()->all();

        return DB::table('radar_digests')->insertOrIgnore(['id' => (string) Str::uuid7(), 'client_id' => $client->id, 'iso_week' => $week,
            'items' => json_encode($items, JSON_THROW_ON_ERROR), 'created_at' => $now->utc()->format('Y-m-d H:i:s.u\Z')]) === 1;
    }

    /** @param array<string, mixed> $row */
    private function insert(array $row): bool
    {
        return Opportunity::insertOnce($row);
    }
}
