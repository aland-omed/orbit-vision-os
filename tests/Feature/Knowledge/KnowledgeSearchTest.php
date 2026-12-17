<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';

use App\Modules\Knowledge\Application\LoadOccasions;
use App\Modules\Knowledge\Domain\InvalidOccasion;
use App\Modules\Knowledge\Domain\OccasionEntry;
use App\Modules\Knowledge\Infrastructure\Occasion;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\WebDomainPolicy;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * p1.roles_v0, Knowledge: the occasion registry seed and its integrity rules, and knowledge_search
 * over client profiles and occasions with its coverage labels, scope and RLS.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->clientA = makeClient('Hawler Bakery');
    $this->clientB = makeClient('Duhok Motors');
});

/** A test-only registry entry (never seeded): a fixture name on an allowlisted fixture URL. */
function knEntry(array $override = []): array
{
    return array_replace([
        'tier' => 'international',
        'name' => 'Fixture occasion (test only)',
        'date_rule' => ['kind' => 'fixed', 'month' => 6, 'day' => 1],
        'requires_announcement' => false,
        'source_url' => 'https://gov.krd/fixture-page',
        'checked_at' => '2026-10-01',
        'verified_by' => 'Test Verifier',
        'notes' => null,
    ], $override);
}

function knRegistryFile(array $entries): string
{
    $file = sys_get_temp_dir().'/orbit-occasions-'.bin2hex(random_bytes(6)).'.php';
    file_put_contents($file, '<?php return '.var_export($entries, true).';');

    return $file;
}

/** A client-tier occasion, written under owner scope (no client UI yet). */
function knClientOccasion(string $clientId, string $name): Occasion
{
    return asOwner(fn () => Occasion::query()->create(knEntry(['tier' => 'client', 'name' => $name]) + ['client_id' => $clientId, 'checked_at' => '2026-10-01']));
}

function knSearch(string $jwt, array $body): TestResponse
{
    return rvCall('POST', '/internal/v1/knowledge/search', $jwt, $body);
}

describe('occasion registry seed', function (): void {
    it('seeds only entries with a source on the domain policy, a check date and a verifier', function (): void {
        $entries = require database_path('occasions/registry.php');
        expect($entries)->toBeArray()->and(array_is_list($entries))->toBeTrue();
        $now = CarbonImmutable::now();
        foreach ($entries as $entry) {
            $parsed = OccasionEntry::fromArray($entry, $now);
            expect(WebDomainPolicy::allows($parsed->sourceUrl))->toBeTrue()
                ->and($parsed->verifiedBy)->not->toBe('')
                ->and($parsed->checkedAt->lessThanOrEqualTo($now))->toBeTrue();
        }

        $report = asOwner(fn () => app(LoadOccasions::class)->handle());
        expect(count($report['created']))->toBe(count($entries))
            ->and(asOwner(fn () => Occasion::query()->count()))->toBe(count($entries));
        foreach (asOwner(fn () => Occasion::query()->get()) as $row) {
            expect([$row->client_id, str_starts_with($row->source_url, 'https://'), $row->verified_by !== ''])->toBe([null, true, true]);
        }
        // Rows without a human-verified source cannot exist (database constraints).
        expect(fn () => asOwner(fn () => Occasion::query()->create(knEntry(['source_url' => 'http://gov.krd/x']))))->toThrow(QueryException::class, 'occasions_source_check');
    });

    it('runs from the seeder and is safe to run twice; a re-verified entry updates its row', function (): void {
        $file = knRegistryFile([knEntry()]);
        expect(asOwner(fn () => app(LoadOccasions::class)->handle($file)))->toBe(['created' => ['international:Fixture occasion (test only)'], 'updated' => [], 'unchanged' => []])
            ->and(asOwner(fn () => app(LoadOccasions::class)->handle($file)))->toBe(['created' => [], 'updated' => [], 'unchanged' => ['international:Fixture occasion (test only)']]);
        $again = knRegistryFile([knEntry(['checked_at' => '2026-10-20', 'verified_by' => 'Second Verifier'])]);
        expect(asOwner(fn () => app(LoadOccasions::class)->handle($again))['updated'])->toBe(['international:Fixture occasion (test only)']);
        $row = asOwner(fn () => Occasion::query()->sole());
        expect([$row->verified_by, $row->checked_at->toDateString()])->toBe(['Second Verifier', '2026-10-20']);

        $this->seed(DatabaseSeeder::class);
        expect(asOwner(fn () => Occasion::query()->count()))->toBe(1 + count(require database_path('occasions/registry.php')));
    });

    it('refuses entries without a source, a check or a verifier, or with an invented-looking date rule', function (array $override, string $message): void {
        expect(fn () => asOwner(fn () => app(LoadOccasions::class)->handle(knRegistryFile([knEntry($override)]))))->toThrow(InvalidOccasion::class, $message);
        expect(asOwner(fn () => Occasion::query()->count()))->toBe(0);
    })->with([
        'no source' => [['source_url' => null], 'source_url must be an https URL on the web domain policy'],
        'source off the allowlist' => [['source_url' => 'https://example.com/holidays'], 'web domain policy'],
        'lookalike domain' => [['source_url' => 'https://gov.krd.evil.example/x'], 'web domain policy'],
        'plain http' => [['source_url' => 'http://gov.krd/x'], 'https URL'],
        'no check date' => [['checked_at' => null], 'checked_at'],
        'a future check' => [['checked_at' => '2099-01-01'], 'checked_at'],
        'no verifier' => [['verified_by' => ' '], 'verified_by'],
        'an impossible date' => [['date_rule' => ['kind' => 'fixed', 'month' => 2, 'day' => 30]], 'does not exist'],
        'a malformed dated rule' => [['date_rule' => ['kind' => 'dated', 'dates' => ['2027-13-01']]], 'real YYYY-MM-DD'],
        'a Hijri date without the announcement flag' => [['date_rule' => ['kind' => 'hijri', 'month' => 10, 'day' => 1]], 'requires_announcement must be true'],
        'a client tier in the agency file' => [['tier' => 'client'], 'tier must be one of'],
        'an unknown key' => [['status' => 'approved'], 'unknown keys: status'],
    ]);
});

describe('knowledge_search', function (): void {
    beforeEach(function (): void {
        asOwner(fn () => app(LoadOccasions::class)->handle(knRegistryFile([
            knEntry(),
            knEntry(['tier' => 'religious', 'name' => 'Stale fixture holiday', 'date_rule' => ['kind' => 'hijri', 'month' => 10, 'day' => 1], 'requires_announcement' => true, 'checked_at' => '2024-01-10']),
        ])));
        $this->ownOccasion = knClientOccasion($this->clientA->id, 'Hawler Bakery anniversary (fixture)');
        $this->otherOccasion = knClientOccasion($this->clientB->id, 'Duhok Motors launch (fixture)');
        $this->jwt = tokenFor($this->clientA, [CapabilityScope::ContextRead, CapabilityScope::KnowledgeRead], 'researcher');
    });

    it('returns client profiles and occasions under the token\'s client, labelled with its coverage', function (): void {
        $data = knSearch($this->jwt, ['query' => '*', 'k' => 20])->assertOk()->json('data');

        expect([$data['stub'], $data['source'], $data['coverage']])->toBe([true, 'clients+occasions+facts', ['client_profile' => 'stub', 'occasions' => 'registry', 'facts' => 'approved_current_full_text', 'semantic' => 'not_available', 'semantic_search' => 'not_available', 'stale' => 'excluded', 'archive' => 'not_available']])
            ->and($data['note'])->toContain('Only fact hits represent approved facts');
        $byKind = collect($data['hits'])->groupBy('kind');
        expect($byKind['client_profile']->pluck('id')->all())->toBe([$this->clientA->id])
            ->and($byKind['occasion']->pluck('fields.name')->all())->toEqualCanonicalizing(['Fixture occasion (test only)', 'Hawler Bakery anniversary (fixture)', 'Stale fixture holiday'])
            ->and($byKind->has('fact'))->toBeFalse();
        $stale = $byKind['occasion']->firstWhere('fields.name', 'Stale fixture holiday');
        $fresh = $byKind['occasion']->firstWhere('fields.name', 'Fixture occasion (test only)');
        expect([$stale['fields']['stale'], $fresh['fields']['stale'], $fresh['client_id'], $fresh['score']])->toBe([true, false, null, null])
            ->and($fresh['fields'])->toMatchArray(['tier' => 'international', 'date_rule' => ['kind' => 'fixed', 'month' => 6, 'day' => 1], 'requires_announcement' => false, 'source_url' => 'https://gov.krd/fixture-page', 'verified_by' => 'Test Verifier'])
            ->and($fresh['fields']['checked_at'])->toStartWith('2026-10-01T');
    });

    it('matches words, filters kinds, and caps hits per kind', function (): void {
        $words = knSearch($this->jwt, ['query' => 'religious bakery', 'filters' => ['kinds' => ['occasion']]])->assertOk()->json('data.hits');
        expect(collect($words)->pluck('fields.name')->all())->toEqualCanonicalizing(['Stale fixture holiday', 'Hawler Bakery anniversary (fixture)']);

        $profiles = knSearch($this->jwt, ['query' => 'Hawler', 'filters' => ['kinds' => ['client_profile']]])->assertOk()->json('data.hits');
        expect(collect($profiles)->pluck('kind')->all())->toBe(['client_profile']);

        expect(knSearch($this->jwt, ['query' => '*', 'k' => 1])->json('data.hits'))->toHaveCount(2)
            ->and(knSearch($this->jwt, ['query' => 'x'])->json('data.hits'))->toBe([]);
    });

    it('never returns another client\'s occasions or profile, under RLS and the filters', function (): void {
        $jwtB = tokenFor($this->clientB, [CapabilityScope::ContextRead, CapabilityScope::KnowledgeRead], 'strategist');
        $names = collect(knSearch($jwtB, ['query' => '*', 'k' => 20])->json('data.hits'))->pluck('fields.name')->all();
        expect($names)->toContain('Duhok Motors launch (fixture)', 'Duhok Motors')->not->toContain('Hawler Bakery anniversary (fixture)', 'Hawler Bakery');

        knSearch($this->jwt, ['query' => '*', 'filters' => ['client_id' => $this->clientB->id]])->assertForbidden()->assertJsonPath('error.code', 'client_isolation');
        // The RLS policy itself: client B's scope sees agency rows and its own only.
        $visible = app(DatabaseScope::class)->runAsClient(ClientId::fromString($this->clientB->id), fn () => Occasion::query()->withoutGlobalScopes()->pluck('name')->all());
        expect($visible)->not->toContain('Hawler Bakery anniversary (fixture)')->toContain('Fixture occasion (test only)');
    });

    it('requires knowledge:read and validates its input', function (): void {
        $noScope = tokenFor($this->clientA, [CapabilityScope::ContextRead], 'researcher');
        knSearch($noScope, ['query' => '*'])->assertForbidden()->assertJsonPath('error.code', 'scope');
        knSearch($this->jwt, ['query' => ''])->assertUnprocessable();
        knSearch($this->jwt, ['query' => '*', 'k' => 21])->assertUnprocessable();
        knSearch($this->jwt, ['query' => '*', 'filters' => ['kinds' => ['not_a_kind']]])->assertUnprocessable();
        knSearch($this->jwt, ['query' => '*', 'filters' => ['tier' => 'krg']])->assertUnprocessable();
    });
});
