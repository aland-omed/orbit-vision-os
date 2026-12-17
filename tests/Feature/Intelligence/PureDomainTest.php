<?php

declare(strict_types=1);

use App\Modules\Costs\Application\CacheAudit;
use App\Modules\Evals\Domain\EvalScorer;
use App\Modules\Occasions\Domain\HijriCalendar;
use App\Modules\Occasions\Domain\OccasionDate;
use App\Modules\Occasions\Domain\OccasionDates;
use App\Modules\Radar\Domain\IsoWeek;
use App\Modules\Radar\Domain\OpportunityScore;
use App\Modules\Radar\Domain\RssParser;
use Carbon\CarbonImmutable;

describe('Hijri conversion', function (): void {
    it('converts 1 Muharram 1 AH to the civil epoch', function (): void {
        expect(HijriCalendar::toGregorian(1, 1, 1)->format('Y-m-d'))->toBe('0622-07-19');
    });

    it('estimates Eid al-Fitr 1447 within a day of the announced 2026-03-20', function (): void {
        $dates = HijriCalendar::gregorianDatesIn(2026, 10, 1);
        expect($dates)->toHaveCount(1);
        expect(abs($dates[0]->diffInDays(CarbonImmutable::parse('2026-03-20', 'UTC'))))->toBeLessThanOrEqual(1);
    });

    it('knows leap years of the 30-year cycle', function (): void {
        expect(HijriCalendar::isLeapYear(2))->toBeTrue()
            ->and(HijriCalendar::isLeapYear(1))->toBeFalse()
            ->and(HijriCalendar::monthLength(2, 12))->toBe(30)
            ->and(HijriCalendar::monthLength(1, 12))->toBe(29);
    });
});

describe('occasion dates', function (): void {
    it('never confirms an announcement-dependent date without an announcement', function (): void {
        foreach ([
            [['kind' => 'hijri', 'month' => 10, 'day' => 1], true],
            [['kind' => 'fixed', 'month' => 3, 'day' => 21], true],
            [['kind' => 'dated', 'dates' => ['2026-05-27']], true],
        ] as [$rule, $needs]) {
            $d = OccasionDates::resolve($rule, $needs, 2026);
            expect($d->status)->toBe(OccasionDate::TENTATIVE)->and($d->window)->toHaveCount(2)->and($d->announcement)->toBeNull();
        }
    });

    it('confirms a rule that needs no announcement and a recorded announcement', function (): void {
        expect(OccasionDates::resolve(['kind' => 'fixed', 'month' => 3, 'day' => 21], false, 2026)->status)->toBe('confirmed');
        $a = ['date' => '2026-03-21', 'source_url' => 'https://gov.krd/x', 'announced_on' => '2026-03-20', 'recorded_by' => 'Owner'];
        $d = OccasionDates::resolve(['kind' => 'hijri', 'month' => 10, 'day' => 1], true, 2026, $a);
        expect($d->status)->toBe('confirmed')->and($d->gregorian)->toBe('2026-03-21')->and($d->basis)->toBe('announcement');
    });

    it('is unknown when a dated rule lists no date that year', function (): void {
        $d = OccasionDates::resolve(['kind' => 'dated', 'dates' => ['2025-05-01']], false, 2026);
        expect($d->status)->toBe('unknown')->and($d->gregorian)->toBeNull();
    });
});

describe('opportunity score', function (): void {
    $now = CarbonImmutable::parse('2026-11-03 09:00:00', 'UTC');

    it('weights relevance, evidence, timing and certainty', function () use ($now): void {
        $ev = [['kind' => 'web', 'trust_tier' => 'official', 'fetched_at' => '2026-11-02T10:00:00Z']];
        $r = OpportunityScore::compute('high', $ev, 20, 'confirmed', $now);
        expect($r['scores'])->toMatchArray(['relevance' => 100, 'evidence' => 100, 'timing' => 100, 'certainty' => 100, 'classified' => true])
            ->and($r['total'])->toBe(100.0);
    });

    it('labels an unclassified opportunity and scores tentative dates lower', function () use ($now): void {
        $ev = [['kind' => 'registry', 'trust_tier' => 'official', 'fetched_at' => '2026-01-01T00:00:00Z']];
        $r = OpportunityScore::compute(null, $ev, 5, 'tentative', $now);
        expect($r['scores']['classified'])->toBeFalse()->and($r['scores']['relevance'])->toBe(40)->and($r['scores']['timing'])->toBe(30)->and($r['scores']['certainty'])->toBe(50)
            ->and($r['total'])->toBe(round(0.4 * 40 + 0.25 * 100 + 0.2 * 30 + 0.15 * 50, 2));
    });

    it('ranks human and press evidence below official and gives no evidence a zero', function () use ($now): void {
        expect(OpportunityScore::compute('low', [['kind' => 'human']], null, 'claim', $now)['scores']['evidence'])->toBe(60)
            ->and(OpportunityScore::compute('low', [['kind' => 'web', 'trust_tier' => 'press', 'fetched_at' => '2025-01-01T00:00:00Z']], null, 'claim', $now)['scores']['evidence'])->toBe(70)
            ->and(OpportunityScore::compute('low', [], null, 'claim', $now)['scores']['evidence'])->toBe(0);
    });

    it('timing bands', function (): void {
        $t = fn (?int $d): int => OpportunityScore::compute('none', [], $d, 'claim', CarbonImmutable::now())['scores']['timing'];
        expect([$t(14), $t(45), $t(10), $t(60), $t(4), $t(1), $t(120), $t(null)])->toBe([100, 100, 60, 60, 30, 10, 10, 30]);
    });
});

describe('iso week', function (): void {
    it('labels weeks in the scheduler timezone and handles year boundaries', function (): void {
        config(['app.schedule_timezone' => 'Asia/Baghdad']);
        expect(IsoWeek::of(CarbonImmutable::parse('2026-11-02 03:00:00', 'UTC')))->toBe('2026-W45')
            ->and(IsoWeek::of(CarbonImmutable::parse('2026-12-31 12:00:00', 'UTC')))->toBe('2026-W53')
            ->and(IsoWeek::of(CarbonImmutable::parse('2027-01-01 12:00:00', 'UTC')))->toBe('2026-W53')
            ->and(IsoWeek::valid('2026-W45'))->toBeTrue()->and(IsoWeek::valid('2026-W54'))->toBeFalse();
    });
});

describe('rss parser', function (): void {
    it('keeps only https links on the web domain policy', function (): void {
        $xml = '<?xml version="1.0"?><rss><channel>'
            .'<item><title>Good</title><link>https://www.kurdistan24.net/en/story/1</link><pubDate>Mon, 02 Nov 2026 08:00:00 +0000</pubDate></item>'
            .'<item><title>Elsewhere</title><link>https://example.com/x</link></item>'
            .'<item><title>Plain http</title><link>http://rudaw.net/x</link></item>'
            .'<item><title></title><link>https://rudaw.net/y</link></item>'
            .'</channel></rss>';
        $items = RssParser::parse($xml, 10);
        expect($items)->toHaveCount(1)->and($items[0]->title)->toBe('Good')->and($items[0]->publishedAt)->toBe('2026-11-02T08:00:00Z');
    });

    it('returns nothing for malformed xml or entities', function (): void {
        expect(RssParser::parse('<rss><channel><item>', 5))->toBe([])
            ->and(RssParser::parse('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&a;</title><link>https://rudaw.net/x</link></item></channel></rss>', 5)[0]->title ?? '')->not->toContain('root:');
    });
});

describe('eval scorer', function (): void {
    $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['answer', 'sources'], 'properties' => [
        'answer' => ['type' => 'string', 'minLength' => 1],
        'sources' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['url'], 'properties' => ['url' => ['type' => 'string'], 'fetched_at' => ['type' => 'string']]]],
    ]];

    it('scores a clean output 100', function () use ($schema): void {
        $r = EvalScorer::score(['answer' => 'Plan the Newroz post.', 'sources' => [['url' => 'https://gov.krd/a', 'fetched_at' => '2026-11-02T10:00:00Z']]], $schema);
        expect($r['schema_valid'])->toBeTrue()->and($r['score'])->toBe(100.0)->and($r['checks'])->toHaveCount(3);
    });

    it('gates a schema-invalid output to zero', function () use ($schema): void {
        $r = EvalScorer::score(['answer' => 'x'], $schema);
        expect($r['schema_valid'])->toBeFalse()->and($r['score'])->toBe(0.0)->and($r['schema_errors'])->not->toBeEmpty()
            ->and(EvalScorer::total(80.0, 90.0, false))->toBe(0.0);
    });

    it('fails placeholders, blank text and empty sources individually', function () use ($schema): void {
        $r = EvalScorer::score(['answer' => 'TODO write this', 'sources' => []], $schema);
        $names = collect($r['checks'])->where('passed', false)->pluck('name')->all();
        expect($names)->toBe(['no_placeholders', 'sources_present'])->and($r['score'])->toBe(33.33);
        $blank = EvalScorer::score(['answer' => '   ', 'sources' => [['url' => 'https://gov.krd/a']]], ['type' => 'object', 'properties' => ['answer' => ['type' => 'string']]]);
        expect(collect($blank['checks'])->firstWhere('name', 'text_filled')['passed'])->toBeFalse();
    });

    it('blends a judgment 60/40 and uses the deterministic score alone without one', function (): void {
        expect(EvalScorer::total(100.0, 50.0, true))->toBe(80.0)->and(EvalScorer::total(66.67, null, true))->toBe(66.67);
    });
});

describe('cache audit', function (): void {
    it('measures the stable prefix and flags a pack with stable data after volatile data', function (): void {
        $good = CacheAudit::auditPack(['client' => ['n' => str_repeat('a', 100)], 'knowledge' => ['facts' => []], 'run' => ['id' => 'r'], 'step' => ['k' => 's'], 'untrusted' => ['t' => 1]]);
        expect($good['ordered'])->toBeTrue()->and($good['first_volatile'])->toBe('run')->and($good['prefix_share'])->toBeGreaterThan(0.5);
        $bad = CacheAudit::auditPack(['run' => ['id' => 'r'], 'client' => ['n' => 'x']]);
        expect($bad['ordered'])->toBeFalse()->and($bad['prefix_bytes'])->toBe(0);
    });

    it('flags prompts that embed dates, times or placeholders', function (): void {
        expect(CacheAudit::promptProblems('You are the Researcher.'))->toBe([])
            ->and(CacheAudit::promptProblems('Today is 2026-11-03 at 09:15 for {{client}}'))->toHaveCount(3);
    });
});
