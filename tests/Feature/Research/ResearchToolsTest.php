<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';

use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Research\Application\SharedResearchCache;
use App\Modules\Research\Infrastructure\ResearchSource;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * p1.roles_v0, Research: web_search answers not_configured (labelled test mode, never results);
 * the web_fetch record re-checks the domain policy and writes append-only research_sources rows
 * under the step's client, run and step.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    rvLoad();
    $this->client = makeClient('Research Client');
    $this->run = rvRun($this->client);
    rvTick();
    $this->discover = rvStep($this->run, 'discover');
    $this->jwt = rvJwt($this, $this->discover);
});

function rsFetch(array $override = []): array
{
    return array_replace([
        'url' => 'https://gov.krd/english/fixture',
        'final_url' => 'https://gov.krd/english/fixture',
        'fetched_at' => CarbonImmutable::now()->subMinute()->toIso8601ZuluString(),
        'http_status' => 200,
        'content_type' => 'text/html; charset=utf-8',
        'content_sha256' => hash('sha256', 'fixture page'),
        'byte_length' => 12,
        'truncated' => false,
    ], $override);
}

function rsSources(): int
{
    return (int) asOwner(fn () => ResearchSource::query()->count());
}

describe('web_search', function (): void {
    it('answers not_configured in labelled test mode and records nothing', function (): void {
        $res = rvCall('POST', '/internal/v1/research/search', $this->jwt, ['query' => 'holidays in Kurdistan'])->assertStatus(409);
        expect($res->json())->toBe(['ok' => false, 'data' => null, 'error' => [
            'code' => 'not_configured',
            'message' => 'Web search is in test mode: no search provider is configured. No results are returned.',
            'reason' => 'no_search_provider',
            'provider' => null,
            'test_mode' => true,
        ]])->and(rsSources())->toBe(0);
    });

    it('stays not_configured with a provider key, because no adapter is built', function (): void {
        config(['orbit.research_sources.search' => ['provider' => 'brave', 'key_present' => true]]);
        rvCall('POST', '/internal/v1/research/search', $this->jwt, ['query' => 'holidays'])->assertStatus(409)
            ->assertJsonPath('error.reason', 'adapter_not_built')->assertJsonPath('error.provider', 'brave')->assertJsonPath('error.test_mode', true)
            ->assertJsonMissingPath('data.results');
        // A provider without a key is not configured either.
        config(['orbit.research_sources.search' => ['provider' => 'brave', 'key_present' => false]]);
        rvCall('POST', '/internal/v1/research/search', $this->jwt, ['query' => 'holidays'])->assertJsonPath('error.reason', 'no_search_provider');
    });

    it('validates input first and needs web:read', function (): void {
        rvCall('POST', '/internal/v1/research/search', $this->jwt, ['query' => ''])->assertUnprocessable();
        rvCall('POST', '/internal/v1/research/search', $this->jwt, ['query' => 'x', 'k' => 11])->assertUnprocessable();
        $strategist = tokenFor($this->client, [CapabilityScope::ContextRead, CapabilityScope::KnowledgeRead], 'strategist');
        rvCall('POST', '/internal/v1/research/search', $strategist, ['query' => 'x'])->assertForbidden()->assertJsonPath('error.code', 'scope');
    });
});

describe('web_fetch record', function (): void {
    it('records a fetch under the token\'s client, run and step, with the trust tier, idempotently', function (): void {
        $res = rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch(), 'fetch:toolu_1')->assertCreated();
        $data = $res->json('data');
        $row = asOwner(fn () => ResearchSource::query()->sole());
        expect([$row->id, $row->client_id, $row->run_id, $row->step_id, $row->host, $row->trust_tier, $row->http_status, $row->content_ref])
            ->toBe([$data['source_id'], $this->client->id, $this->run->id, $this->discover->id, 'gov.krd', 'official', 200, null])
            ->and($data)->toMatchArray(['url' => 'https://gov.krd/english/fixture', 'trust_tier' => 'official', 'content_hash' => hash('sha256', 'fixture page'), 'seen_before' => false]);

        // Same key and body: the first answer, nothing new. Same key, other body: conflict.
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch(['fetched_at' => $row->fetched_at->toIso8601ZuluString('microsecond')]), 'fetch:toolu_1')->assertOk()->assertJsonPath('data.source_id', $data['source_id']);
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch(['http_status' => 404]), 'fetch:toolu_1')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
        expect(rsSources())->toBe(1);

        // A later fetch of the same page and content is a cache hint; a press subdomain is press.
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch(), 'fetch:toolu_2')->assertCreated()->assertJsonPath('data.seen_before', true);
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch(['url' => 'https://rudaw.net/a', 'final_url' => 'https://www.rudaw.net/english/a']), 'fetch:toolu_3')
            ->assertCreated()->assertJsonPath('data.trust_tier', 'press');
        expect(rsSources())->toBe(3);
    });

    it('refuses any URL outside the web domain policy and records nothing', function (array $override): void {
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch($override), 'fetch:bad')
            ->assertForbidden()->assertJsonPath('error.code', 'domain_policy');
        expect(rsSources())->toBe(0);
    })->with([
        'another domain' => [['url' => 'https://example.com/a', 'final_url' => 'https://example.com/a']],
        'a redirect off the allowlist' => [['final_url' => 'https://evil.example/landing']],
        'a lookalike suffix' => [['url' => 'https://notrudaw.net/a', 'final_url' => 'https://notrudaw.net/a']],
        'an allowed name as a prefix' => [['url' => 'https://rudaw.net.evil.example/a', 'final_url' => 'https://rudaw.net.evil.example/a']],
        'a trailing dot' => [['url' => 'https://rudaw.net./a', 'final_url' => 'https://rudaw.net./a']],
        'another port' => [['url' => 'https://gov.krd:8443/a', 'final_url' => 'https://gov.krd:8443/a']],
        'user info' => [['url' => 'https://user@gov.krd/a', 'final_url' => 'https://user@gov.krd/a']],
    ]);

    it('validates the record body and the idempotency key', function (array $override, string $field): void {
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch($override), 'fetch:v')->assertUnprocessable()->assertJsonPath('error.code', 'invalid_input');
        expect(rsSources())->toBe(0);
    })->with([
        'an old fetch time' => [['fetched_at' => '2026-01-01T00:00:00Z'], 'fetched_at'],
        'a future fetch time' => [['fetched_at' => CarbonImmutable::now()->addHour()->toIso8601ZuluString()], 'fetched_at'],
        'a bad hash' => [['content_sha256' => 'ABC'], 'content_sha256'],
        'a status out of range' => [['http_status' => 700], 'http_status'],
        'a non-http scheme' => [['url' => 'ftp://gov.krd/a'], 'url'],
        'an extra key' => [['content' => 'the page text'], 'body'],
    ]);

    it('needs an idempotency key, a step token and a running step', function (): void {
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch())->assertUnprocessable();
        $noStep = tokenFor($this->client, [CapabilityScope::ContextRead, CapabilityScope::WebRead], 'researcher');
        rvCall('POST', '/internal/v1/research/fetch', $noStep, rsFetch(), 'k')->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $strategist = tokenFor($this->client, [CapabilityScope::ContextRead], 'strategist');
        rvCall('POST', '/internal/v1/research/fetch', $strategist, rsFetch(), 'k')->assertForbidden()->assertJsonPath('error.code', 'scope');

        config(['orbit.research_sources.max_fetches_per_step' => 1]);
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch(), 'k1')->assertCreated();
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch(), 'k2')->assertStatus(409)->assertJsonPath('error.code', 'fetch_limit');

        // After completion the step's token is revoked: nothing more is recorded.
        rvComplete($this, $this->discover, rvEnvelope(rvDiscover()))->assertOk();
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch(), 'k3')->assertUnauthorized();
    });

    it('keeps sources append-only and isolated by client', function (): void {
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch(), 'k1')->assertCreated();
        $other = makeClient('Other Client');
        $seen = app(DatabaseScope::class)->runAsClient(ClientId::fromString($other->id), fn () => ResearchSource::query()->withoutGlobalScopes()->count());
        expect($seen)->toBe(0);
        foreach (['update research_sources set http_status = 500', 'delete from research_sources'] as $sql) {
            expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::statement($sql))))->toThrow(QueryException::class, 'permission denied');
        }
        // A row for another client's step is refused by the step trigger.
        expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::table('research_sources')->insert([
            'id' => (string) Str::uuid7(), 'client_id' => $other->id, 'run_id' => $this->run->id, 'step_id' => $this->discover->id,
            'url' => 'https://gov.krd/a', 'final_url' => 'https://gov.krd/a', 'host' => 'gov.krd', 'fetched_at' => now(), 'http_status' => 200,
            'content_hash' => hash('sha256', 'x'), 'byte_length' => 1, 'truncated' => false, 'trust_tier' => 'official',
            'idempotency_key' => hash('sha256', 'x'), 'request_hash' => hash('sha256', 'x'),
        ]))))->toThrow(QueryException::class, 'does not match the step');
    });
});

describe('web_fetch from the shared cache', function (): void {
    it('keeps the original fetch time and refuses a record no live entry backs', function (): void {
        $text = 'cached public page';
        $old = CarbonImmutable::now()->subHours(3);
        $body = ['from_cache' => true, 'fetched_at' => $old->toIso8601ZuluString('microsecond'), 'content_sha256' => hash('sha256', $text), 'byte_length' => strlen($text)];
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch($body), 'fetch:cache_0')->assertStatus(422);

        app(SharedResearchCache::class)->store('https://gov.krd/english/fixture', 'https://gov.krd/english/fixture', $old, $text, $old->addMinute());
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch($body), 'fetch:cache_1')->assertCreated()
            ->assertJsonPath('data.fetched_at', $old->utc()->toIso8601ZuluString('microsecond'));
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch($body + ['final_url' => 'https://gov.krd/other']), 'fetch:cache_2')->assertStatus(422);
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, rsFetch(['fetched_at' => $old->toIso8601ZuluString('microsecond')]), 'fetch:cache_3')->assertStatus(422);
    });
});

describe('shared cache writes and reads', function (): void {
    function rcStore(string $jwt, string $text, array $over = []): array
    {
        return $over + ['url' => 'https://gov.krd/english/fixture', 'final_url' => 'https://gov.krd/english/fixture', 'fetched_at' => CarbonImmutable::now()->subMinute()->toIso8601ZuluString('microsecond'), 'content_text' => $text];
    }

    it('stores only text the same running step recorded, and marks a lookup untrusted', function (): void {
        $text = 'public page text';
        $fetch = rsFetch(['content_sha256' => hash('sha256', $text), 'byte_length' => strlen($text)]);
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, $fetch, 'fetch:rc_1')->assertCreated();
        rvCall('POST', '/internal/v1/research/cache/store', $this->jwt, rcStore($this->jwt, $text, ['fetched_at' => $fetch['fetched_at']]))->assertOk()->assertJsonPath('data.stored', true);

        // Another client's step reads it back, marked untrusted.
        $other = makeClient('Other Client');
        $run = rvRun($other, 'rv-run-2');
        rvTick();
        $jwtB = rvJwt($this, rvStep($run, 'discover'));
        rvCall('POST', '/internal/v1/research/cache/lookup', $jwtB, ['url' => 'https://gov.krd/english/fixture'])
            ->assertOk()->assertJsonPath('data.hit', true)->assertJsonPath('data.entry.untrusted', true)->assertJsonPath('data.entry.content_text', $text);
    });

    it('refuses forged text, a step that never fetched it, and another client\'s fetch', function (): void {
        $text = 'public page text';
        $fetch = rsFetch(['content_sha256' => hash('sha256', $text), 'byte_length' => strlen($text)]);
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, $fetch, 'fetch:rc_2')->assertCreated();
        rvCall('POST', '/internal/v1/research/cache/store', $this->jwt, rcStore($this->jwt, 'forged poison text'))->assertStatus(422)->assertJsonPath('error.code', 'not_cacheable');

        $other = makeClient('Other Client');
        $run = rvRun($other, 'rv-run-2');
        rvTick();
        $jwtB = rvJwt($this, rvStep($run, 'discover'));
        rvCall('POST', '/internal/v1/research/cache/store', $jwtB, rcStore($jwtB, $text))->assertStatus(422);
        rvCall('POST', '/internal/v1/research/cache/lookup', $jwtB, ['url' => 'https://gov.krd/english/fixture'])->assertOk()->assertJsonPath('data.hit', false);
    });

    it('refuses a store from a step that is not running', function (): void {
        $text = 'public page text';
        $fetch = rsFetch(['content_sha256' => hash('sha256', $text), 'byte_length' => strlen($text)]);
        rvCall('POST', '/internal/v1/research/fetch', $this->jwt, $fetch, 'fetch:rc_3')->assertCreated();
        asOwner(fn () => DB::table('run_steps')->where('id', $this->discover->id)->update(['status' => 'completed']));
        rvCall('POST', '/internal/v1/research/cache/store', $this->jwt, rcStore($this->jwt, $text, ['fetched_at' => $fetch['fetched_at']]))->assertStatus(409)->assertJsonPath('error.code', 'step_not_running');
    });
});
