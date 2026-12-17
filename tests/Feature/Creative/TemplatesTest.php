<?php

declare(strict_types=1);

use App\Modules\Creative\Application\SyncTemplates;
use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Creative\Infrastructure\TemplateVersion;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
const SHA_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const SHA_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

/** A render-service fixture result in the shape of docs/API-CONTRACTS.md "Phase 3 templates". */
function fixtureResult(string $locale, string $size, string $status = 'pass'): array
{
    return [
        'locale' => $locale, 'size' => $size, 'status' => $status,
        'failures' => $status === 'pass' ? [] : ['golden differs: 900 of 1000 pixels'], 'warnings' => [],
        'slot_integrity' => ['equal' => true, 'slots' => []], 'fonts' => ['custom_only' => true, 'system' => []], 'glyphs' => ['missing' => []],
        'golden' => ['present' => true, 'differing_pixels' => 0, 'total_pixels' => 1000, 'ratio' => $status === 'pass' ? 0 : 0.9, 'status' => $status],
        'png_base64' => PNG_1X1,
    ];
}

/** @param array<string, string> $statusByLocale */
function fakeRender(string $sha = SHA_A, array $statusByLocale = []): void
{
    Http::fake([
        '*/templates*' => Http::response(['ok' => true, 'error' => null, 'data' => ['commit' => $sha, 'templates' => [[
            'key' => 'feed_post_v1', 'title' => 'Feed post', 'kind' => 'feed_post', 'scale' => 2, 'locales' => ['ckb', 'ar', 'en'],
            'sizes' => [['w' => 1080, 'h' => 1080], ['w' => 1080, 'h' => 1350]], 'schema' => ['type' => 'object'],
        ]]]]),
        '*/fixtures' => function () use ($statusByLocale) {
            $results = [];
            foreach (['ckb', 'ar', 'en'] as $locale) {
                foreach (['1080x1080', '1080x1350'] as $size) {
                    $results[] = fixtureResult($locale, $size, $statusByLocale[$locale] ?? 'pass');
                }
            }
            $pass = ! in_array('fail', $statusByLocale, true);

            return Http::response(['ok' => true, 'error' => null, 'data' => [
                'template_key' => 'feed_post_v1', 'template_version' => SHA_A, 'status' => $pass ? 'pass' : 'fail',
                'passed' => 0, 'total' => 6, 'chromium' => '1.0', 'results' => $results,
            ]]);
        },
    ]);
}

beforeEach(function (): void {
    $this->withHeader('Accept', 'application/json');
    Storage::fake('local');
    Http::preventStrayRequests();
});

it('registers templates and records a passing fixture run per version with stored renders', function (): void {
    fakeRender();
    $rows = app(SyncTemplates::class)->handle();

    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['key' => 'feed_post_v1', 'version' => 1, 'status' => 'pass', 'passed' => 6, 'total' => 6]);
    $version = asOwner(fn () => TemplateVersion::query()->firstOrFail());
    expect($version->fixture_status)->toBe('pass')
        ->and($version->commit_sha)->toBe(SHA_A)
        ->and($version->client_id)->toBeNull()
        ->and($version->fixture_report['results'][0])->not->toHaveKey('png_base64')
        ->and($version->fixture_report['results'][0]['image'])->toBeTrue();
    Storage::disk('local')->assertExists(TemplateVersion::imagePath('feed_post_v1', SHA_A, 'ckb', '1080x1080'));
});

it('is idempotent for a commit and numbers a new commit as the next version', function (): void {
    fakeRender();
    app(SyncTemplates::class)->handle();
    app(SyncTemplates::class)->handle();
    expect(asOwner(fn () => [Template::query()->count(), TemplateVersion::query()->count()]))->toBe([1, 1]);

    Http::swap(new Factory);
    Http::preventStrayRequests();
    fakeRender(SHA_B);
    $rows = app(SyncTemplates::class)->handle(SHA_B);
    expect($rows[0]['version'])->toBe(2)->and(asOwner(fn () => TemplateVersion::query()->count()))->toBe(2);
});

it('marks a version fail when any fixture fails, and error when the render service is down', function (): void {
    fakeRender(SHA_A, ['ar' => 'fail']);
    $rows = app(SyncTemplates::class)->handle();
    expect($rows[0]['status'])->toBe('fail')->and($rows[0]['passed'])->toBe(4);

    Http::fake(['*' => Http::failedConnection()]);
    $this->artisan('templates:sync')->assertFailed();
});

it('never records pass when the service reports pass but a result failed', function (): void {
    fakeRender(SHA_A, ['en' => 'fail']);
    Http::fake([
        '*/templates*' => Http::response(['ok' => true, 'error' => null, 'data' => ['commit' => SHA_A, 'templates' => [[
            'key' => 'feed_post_v1', 'title' => 'Feed post', 'kind' => 'feed_post', 'scale' => 2, 'locales' => ['en'], 'sizes' => [['w' => 1080, 'h' => 1080]], 'schema' => [],
        ]]]]),
        '*/fixtures' => Http::response(['ok' => true, 'error' => null, 'data' => ['status' => 'pass', 'results' => [fixtureResult('en', '1080x1080', 'fail')]]]),
    ]);
    expect(app(SyncTemplates::class)->handle()[0]['status'])->toBe('fail');
});

it('records error with the reason when the service refuses the fixture run', function (): void {
    Http::fake([
        '*/templates*' => Http::response(['ok' => true, 'error' => null, 'data' => ['commit' => SHA_A, 'templates' => [[
            'key' => 'feed_post_v1', 'title' => 'Feed post', 'kind' => 'feed_post', 'scale' => 2, 'locales' => ['en'], 'sizes' => [['w' => 1080, 'h' => 1080]], 'schema' => [],
        ]]]]),
        '*/fixtures' => Http::response(['ok' => false, 'data' => null, 'error' => ['code' => 'template_invalid', 'message' => 'bad schema']], 422),
    ]);
    $rows = app(SyncTemplates::class)->handle();
    $version = asOwner(fn () => TemplateVersion::query()->firstOrFail());
    expect($rows[0]['status'])->toBe('error')->and($version->fixture_report['error'])->toContain('template_invalid');
});

it('enforces the table rules: pass needs every fixture, commits are 40 hex, no deletes', function (): void {
    fakeRender();
    app(SyncTemplates::class)->handle();
    $id = asOwner(fn () => TemplateVersion::query()->firstOrFail()->id);

    expect(fn () => asOwner(fn () => DB::table('template_versions')->where('id', $id)->update(['fixture_status' => 'pass', 'fixtures_passed' => 1, 'fixtures_total' => 2])))->toThrow(QueryException::class);
    expect(fn () => asOwner(fn () => DB::table('template_versions')->where('id', $id)->update(['commit_sha' => 'abc'])))->toThrow(QueryException::class);
    expect(fn () => asOwner(fn () => DB::table('template_versions')->where('id', $id)->delete()))->toThrow(QueryException::class);
    expect(fn () => asOwner(fn () => DB::table('templates')->delete()))->toThrow(QueryException::class);
});

it('shows agency templates to a client scope but isolates client templates', function (): void {
    fakeRender();
    app(SyncTemplates::class)->handle();
    $a = makeClient('Client A');
    $b = makeClient('Client B');
    asOwner(fn () => Template::query()->create(['client_id' => $b->id, 'key' => 'feed_post_v1', 'name' => 'B only', 'kind' => 'feed_post', 'schema' => [], 'meta' => []]));

    $seen = app(DatabaseScope::class)->runAsClient(ClientId::fromString($a->id), fn () => Template::query()->pluck('name')->all());
    expect($seen)->toBe(['Feed post']);
    $count = app(DatabaseScope::class)->runAsClient(ClientId::fromString($a->id), fn () => DB::table('templates')->count());
    expect($count)->toBe(1);
    // A client scope cannot write the agency row.
    expect(fn () => app(DatabaseScope::class)->runAsClient(ClientId::fromString($a->id), fn () => Template::query()->create(['client_id' => null, 'key' => 'x_v1', 'name' => 'X', 'kind' => 'story', 'schema' => [], 'meta' => []])))->toThrow(QueryException::class);
});

it('serves the registry and stored renders to the owner and refuses the anonymous caller', function (): void {
    fakeRender(SHA_A, ['en' => 'fail']);
    app(SyncTemplates::class)->handle();
    $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $template = asOwner(fn () => Template::query()->firstOrFail());
    $version = asOwner(fn () => TemplateVersion::query()->firstOrFail());

    $this->getJson('/api/v1/templates')->assertUnauthorized();
    $this->actingAs($owner)->getJson('/api/v1/templates')->assertOk()
        ->assertJsonPath('data.templates.0.key', 'feed_post_v1')
        ->assertJsonPath('data.templates.0.latest_version.fixture_status', 'fail')
        ->assertJsonPath('data.templates.0.latest_version.fixtures_passed', 4);
    $show = $this->actingAs($owner)->getJson("/api/v1/templates/{$template->id}")->assertOk();
    expect($show->json('data.versions.0.results'))->toHaveCount(6)->and($show->json('data.versions.0.results.5.status'))->toBe('fail');
    $this->get("/api/v1/template-versions/{$version->id}/fixtures/ckb/1080x1080/image")->assertOk()->assertHeader('content-type', 'image/png');
    $this->get("/api/v1/template-versions/{$version->id}/fixtures/ckb/9999x9999/image")->assertNotFound();
    $this->get("/api/v1/template-versions/{$version->id}/fixtures/fr/1080x1080/image")->assertNotFound();
});

it('shows honest empty registry and 404 for an unknown template', function (): void {
    $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->actingAs($owner)->getJson('/api/v1/templates')->assertOk()->assertJsonCount(0, 'data.templates');
    $this->actingAs($owner)->getJson('/api/v1/templates/'.Str::uuid())->assertNotFound();
});
