<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\ClientMember;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Application\ClientMemory;
use App\Modules\Knowledge\Infrastructure\ClientFact;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\BuildContextPack;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->client = makeClient('Memory client');
    $this->url = "/api/v1/clients/{$this->client->id}";
    $this->fact = ['subject' => 'Coffee', 'attribute' => 'price', 'value' => ['amount' => '5.00', 'currency' => 'USD'], 'locale' => 'en', 'source_ref' => 'Owner price list version1', 'checked_at' => now()->subMinute()->toIso8601String()];
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
});

function memoryPost(string $url, array $data, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? 'memory:'.Str::uuid7())->postJson($url, $data);
}

it('creates clients idempotently and protects optimistic profile edits and budget fields', function (): void {
    $body = ['name' => 'New client', 'slug' => 'new-client', 'languages' => ['en', 'ckb']];
    $first = memoryPost('/api/v1/clients', $body, 'client-create-key')->assertCreated()->json('data');
    memoryPost('/api/v1/clients', $body, 'client-create-key')->assertOk()->assertJsonPath('data.id', $first['id']);
    memoryPost('/api/v1/clients', array_replace($body, ['name' => 'Changed']), 'client-create-key')->assertStatus(409);
    $this->withHeader('Idempotency-Key', 'profile-edit-key')->patchJson('/api/v1/clients/'.$first['id'], ['city' => 'Hawler', 'expected_updated_at' => $first['updated_at']])->assertOk()->assertJsonPath('data.city', 'Hawler');
    $this->withHeader('Idempotency-Key', 'profile-stale-key')->patchJson('/api/v1/clients/'.$first['id'], ['city' => 'Another', 'expected_updated_at' => $first['updated_at']])->assertStatus(409);
    $this->patchJson('/api/v1/clients/'.$first['id'], ['monthly_ai_budget_usd' => '9999', 'expected_updated_at' => $first['updated_at']])->assertUnprocessable();
});

it('requires explicit approval and retains immutable fact versions without hiding approved data under a draft', function (): void {
    $first = memoryPost($this->url.'/facts', $this->fact, 'fact-create-key')->assertCreated()->json('data.fact');
    memoryPost($this->url.'/facts', $this->fact, 'fact-create-key')->assertOk()->assertJsonPath('data.fact.id', $first['id']);
    expect(asOwner(fn () => app(ClientMemory::class)->currentFacts($this->client->id)->count()))->toBe(0);
    memoryPost($this->url.'/facts/'.$first['id'].'/approve', ['expected_version' => 1])->assertCreated();
    $second = memoryPost($this->url.'/facts', array_replace($this->fact, ['value' => ['amount' => '6.00', 'currency' => 'USD'], 'parent_id' => $first['id']]))->assertCreated()->json('data.fact');
    expect(asOwner(fn () => app(ClientMemory::class)->currentFacts($this->client->id)->value('id')))->toBe($first['id']);
    memoryPost($this->url.'/facts/'.$second['id'].'/approve', ['expected_version' => 2])->assertCreated();
    expect(asOwner(fn () => app(ClientMemory::class)->currentFacts($this->client->id)->value('id')))->toBe($second['id']);
    asOwner(function () use ($first): void {
        expect(ClientFact::query()->findOrFail($first['id'])->getAttribute('value'))->toBe(['amount' => '5.00', 'currency' => 'USD']);
        expect(fn () => DB::transaction(fn () => DB::table('client_facts')->where('id', $first['id'])->update(['value' => '"tampered"'])))->toThrow(QueryException::class, 'immutable');
    });
    $this->getJson($this->url.'/memory')->assertOk()->assertJsonPath('data.facts.0.retrieval_status', 'current')->assertJsonPath('data.facts.1.retrieval_status', 'superseded');
});

it('excludes expired stale and future facts and does not resurrect a superseded price', function (): void {
    $first = memoryPost($this->url.'/facts', $this->fact)->json('data.fact');
    memoryPost($this->url.'/facts/'.$first['id'].'/approve', ['expected_version' => 1]);
    $expired = memoryPost($this->url.'/facts', $this->fact + ['parent_id' => $first['id'], 'valid_from' => now()->subDays(2)->toIso8601String(), 'valid_to' => now()->subDay()->toIso8601String()])->json('data.fact');
    memoryPost($this->url.'/facts/'.$expired['id'].'/approve', ['expected_version' => 2]);
    foreach ([['checked_at' => now()->subDays(100)->toIso8601String()], ['valid_from' => now()->addDay()->toIso8601String()]] as $extra) {
        $fact = memoryPost($this->url.'/facts', array_replace($this->fact, $extra))->json('data.fact');
        memoryPost($this->url.'/facts/'.$fact['id'].'/approve', ['expected_version' => 1]);
    }
    expect(asOwner(fn () => app(ClientMemory::class)->currentFacts($this->client->id)->count()))->toBe(0);
    $token = tokenFor($this->client, [CapabilityScope::KnowledgeRead]);
    $this->withToken($token)->postJson('/internal/v1/knowledge/search', ['query' => '*', 'filters' => ['kinds' => ['fact']]])->assertOk()->assertJsonCount(0, 'data.hits');
});

it('keeps the current approved fact until a future revision becomes effective', function (): void {
    $first = memoryPost($this->url.'/facts', $this->fact)->json('data.fact');
    memoryPost($this->url.'/facts/'.$first['id'].'/approve', ['expected_version' => 1]);
    $future = memoryPost($this->url.'/facts', $this->fact + ['parent_id' => $first['id'], 'valid_from' => now()->addDay()->toIso8601String()])->json('data.fact');
    memoryPost($this->url.'/facts/'.$future['id'].'/approve', ['expected_version' => 2]);
    expect(asOwner(fn () => app(ClientMemory::class)->currentFacts($this->client->id)->value('id')))->toBe($first['id']);
});

it('requires same-client approved logos and stores private normalized assets', function (): void {
    $asset = $this->withHeader('Idempotency-Key', 'asset-create-key')->post($this->url.'/assets', ['image' => UploadedFile::fake()->image('logo.jpg', 100, 100), 'provenance_note' => 'Owner licensed logo'])->assertCreated()->json('data.asset');
    expect($asset)->not->toHaveKey('storage_key');
    $kit = ['colors' => ['primary' => '#123456'], 'typography' => ['body' => 'Vazirmatn'], 'tone' => 'Direct', 'restrictions' => [], 'disclaimers' => [], 'languages' => ['en', 'ckb'], 'logo_asset_ids' => [$asset['id']]];
    memoryPost($this->url.'/brand-kits', $kit)->assertUnprocessable();
    memoryPost($this->url.'/assets/'.$asset['id'].'/approve', [])->assertCreated();
    $brand = memoryPost($this->url.'/brand-kits', $kit)->assertCreated()->json('data.brand_kit');
    memoryPost($this->url.'/brand-kits/'.$brand['id'].'/approve', ['expected_version' => 1])->assertCreated();
    $this->get($this->url.'/assets/'.$asset['id'].'/file')->assertOk()->assertHeader('content-type', 'image/png');
    $other = makeClient('Other');
    memoryPost('/api/v1/clients/'.$other->id.'/brand-kits', $kit)->assertUnprocessable();
    $this->getJson('/api/v1/clients/'.$other->id.'/assets/'.$asset['id'].'/file')->assertNotFound();
    Http::assertNothingSent();
});

it('enforces tenant RLS and approval permissions and rejects cross-client parents', function (): void {
    $fact = memoryPost($this->url.'/facts', $this->fact)->json('data.fact');
    $other = makeClient('Other');
    memoryPost('/api/v1/clients/'.$other->id.'/facts', $this->fact + ['parent_id' => $fact['id']])->assertNotFound();
    app(DatabaseScope::class)->runAsClient(ClientId::fromString($other->id), function (): void {
        expect(ClientFact::query()->count())->toBe(0)->and(DB::table('client_facts')->count())->toBe(0);
    });
    $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
    $this->actingAs($producer);
    memoryPost($this->url.'/facts/'.$fact['id'].'/approve', ['expected_version' => 1])->assertForbidden();
    $viewer = asOwner(fn () => User::factory()->role(Role::ClientViewer)->create());
    $this->actingAs($viewer);
    $this->getJson($this->url.'/memory')->assertNotFound();
    memoryPost($this->url.'/facts', $this->fact)->assertNotFound();
});

it('lets a client viewer read only their member client and never approve or write memory', function (): void {
    $fact = memoryPost($this->url.'/facts', $this->fact)->json('data.fact');
    $other = makeClient('Unrelated');
    $viewer = asOwner(fn () => User::factory()->role(Role::ClientViewer)->create());
    asOwner(fn () => ClientMember::query()->create(['client_id' => $this->client->id, 'user_id' => $viewer->id]));
    $this->actingAs($viewer)->getJson($this->url.'/memory')->assertOk()->assertJsonCount(1, 'data.facts');
    $this->getJson('/api/v1/clients/'.$other->id.'/memory')->assertNotFound();
    memoryPost($this->url.'/facts', $this->fact)->assertForbidden();
    memoryPost($this->url.'/facts/'.$fact['id'].'/approve', ['expected_version' => 1])->assertForbidden();
});

it('requires named brand maps rather than JSON lists', function (): void {
    $body = ['colors' => ['#123456'], 'typography' => ['Vazirmatn'], 'tone' => 'Direct', 'restrictions' => [], 'disclaimers' => [], 'languages' => ['en'], 'logo_asset_ids' => []];
    memoryPost($this->url.'/brand-kits', $body)->assertUnprocessable();
    memoryPost($this->url.'/brand-kits', array_replace($body, ['colors' => ['primary' => '#123456'], 'typography' => []]))->assertUnprocessable();
});

it('pins approved version IDs into immutable context snapshots', function (): void {
    $first = memoryPost($this->url.'/facts', $this->fact)->json('data.fact');
    memoryPost($this->url.'/facts/'.$first['id'].'/approve', ['expected_version' => 1]);
    $run = makeRun($this->client);
    $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'discover', 'role_key' => 'researcher', 'status' => 'queued']));
    $definition = WorkflowDefinition::fromArray(json_decode(file_get_contents(database_path('workflows/occasion_brief.json')), true), null)->step('discover');
    $builder = app(BuildContextPack::class);
    $pack = $builder->handle($step, $definition);
    expect($pack->content['knowledge']['facts'][0]['id'])->toBe($first['id']);
    $revision = memoryPost($this->url.'/facts', array_replace($this->fact, ['parent_id' => $first['id'], 'value' => ['amount' => '8.00', 'currency' => 'USD']]))->json('data.fact');
    memoryPost($this->url.'/facts/'.$revision['id'].'/approve', ['expected_version' => 2]);
    expect($builder->handle($step, $definition)->content['knowledge']['facts'][0]['id'])->toBe($first['id']);
    $newStep = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'assess', 'role_key' => 'strategist', 'status' => 'queued']));
    expect($builder->handle($newStep, $definition)->content['knowledge']['facts'][0]['id'])->toBe($revision['id']);
});
