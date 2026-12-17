<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Application\ClientMemory;
use App\Modules\Knowledge\Application\ExtractDocument;
use App\Modules\Knowledge\Application\IndexEmbeddings;
use App\Modules\Knowledge\Domain\EmbeddingProvider;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Knowledge\Infrastructure\ClientDocument;
use App\Modules\Knowledge\Infrastructure\ClientFact;
use App\Modules\Knowledge\Infrastructure\Embeddings\NotConfiguredEmbeddingProvider;
use App\Modules\Knowledge\Infrastructure\Embeddings\OpenAiEmbeddingProvider;
use App\Modules\Knowledge\Infrastructure\ExtractClientDocument;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** p2.knowledge: document extraction states, glossary and lessons, embeddings provider, hybrid search. */
function engineStub(string $body, int $exit = 0): string
{
    $dir = sys_get_temp_dir().'/orbit-tools-'.Str::uuid7();
    mkdir($dir, 0700, true);
    file_put_contents($dir.'/pdftotext', "#!/bin/sh\nif [ \"\$1\" = \"-v\" ]; then echo 'pdftotext version 0.0-test' >&2; exit 0; fi\ncat <<'EOT'\n{$body}\nEOT\nexit {$exit}\n");
    chmod($dir.'/pdftotext', 0700);

    return $dir;
}

function enginePdf(string $title = 'Menu'): TestResponse
{
    return test()->withHeader('Idempotency-Key', 'doc:'.Str::uuid7())->post(test()->url.'/documents', ['title' => $title, 'locale' => 'en', 'file' => UploadedFile::fake()->createWithContent('menu.pdf', "%PDF-1.4\n%fake body\n")], ['Accept' => 'application/json']);
}

function engineFact(string $clientId, string $subject, string $attribute, string $value, array $over = []): ClientFact
{
    $owner = test()->owner;

    return asOwner(fn () => ClientFact::query()->create($over + ['id' => (string) Str::uuid7(), 'client_id' => $clientId, 'lineage_id' => (string) Str::uuid7(), 'version' => 1,
        'subject' => $subject, 'attribute' => $attribute, 'value' => $value, 'locale' => 'en', 'source_ref' => 'fixture', 'checked_at' => now()->subDay(), 'status' => 'approved',
        'created_by' => $owner->id, 'approved_by' => $owner->id, 'approved_at' => now(), 'created_at' => now()]));
}

function engineSearch(string $jwt, array $body): TestResponse
{
    return rvCall('POST', '/internal/v1/knowledge/search', $jwt, $body);
}

/** Deterministic fake: words map to axes, so "beverage" is semantically near "coffee" without sharing a word. */
function fakeProvider(): EmbeddingProvider
{
    return new class implements EmbeddingProvider
    {
        public int $calls = 0;

        public function status(): array
        {
            return ['state' => 'ready', 'reason' => null];
        }

        public function model(): string
        {
            return 'fake-embed';
        }

        public function embed(array $texts): array
        {
            $this->calls++;
            $vectors = array_map(function (string $t): array {
                $v = array_fill(0, self::DIMENSIONS, 0.0);
                $v[preg_match('/coffee|beverage/i', $t) === 1 ? 0 : (preg_match('/tea/i', $t) === 1 ? 1 : 2)] = 1.0;

                return $v;
            }, $texts);

            return ['vectors' => $vectors, 'input_tokens' => 10 * count($texts)];
        }

        public function estimateUsd(int $inputTokens): string
        {
            return bcdiv((string) $inputTokens, '1000000', 8);
        }
    };
}

beforeEach(function (): void {
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->client = makeClient('Engine client');
    $this->other = makeClient('Other client');
    $this->url = "/api/v1/clients/{$this->client->id}";
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
    config(['orbit.knowledge.tool_dirs' => [], 'orbit.knowledge.pdftotext' => null]);
});

describe('document extraction', function (): void {
    it('ends extractor_unavailable when pdftotext is missing, labelled and with no text', function (): void {
        $id = enginePdf()->assertCreated()->json('data.document.id');

        $doc = asOwner(fn () => ClientDocument::query()->findOrFail($id));
        expect($doc->status)->toBe('extractor_unavailable')->and($doc->text_asset_id)->toBeNull()->and($doc->status_note)->toContain('not installed')
            ->and(asOwner(fn () => ClientAsset::query()->where('kind', 'extracted_text')->count()))->toBe(0);
    });

    it('extracts text with a local tool, stores it as an asset and proposes suspected facts only', function (): void {
        $dir = engineStub("Opening hours: 9am to 11pm\nprice: 5 USD\nno label here\nSpecialty: Kurdish coffee");
        config(['orbit.knowledge.tool_dirs' => [$dir]]);

        $id = enginePdf('Cafe menu')->assertCreated()->json('data.document.id');

        $doc = asOwner(fn () => ClientDocument::query()->findOrFail($id));
        expect($doc->status)->toBe('extracted')->and($doc->extractor)->toContain('pdftotext version 0.0-test')->and($doc->proposed_fact_count)->toBe(3);
        $asset = asOwner(fn () => ClientAsset::query()->findOrFail($doc->text_asset_id));
        expect($asset->kind)->toBe('extracted_text')->and($asset->mime)->toBe('text/plain')
            ->and(Storage::disk('local')->get($asset->storage_key))->toContain('Specialty: Kurdish coffee');
        $facts = asOwner(fn () => ClientFact::query()->where('source_ref', 'like', "document:{$id}#%")->orderBy('source_ref')->get());
        expect($facts->pluck('status')->unique()->all())->toBe(['suspected'])->and($facts->pluck('attribute')->all())->toBe(['Opening hours', 'price (text)', 'Specialty'])
            ->and($facts->pluck('approved_by')->filter()->all())->toBe([]);
        // Proposed facts are not retrievable until the owner approves them.
        expect(asOwner(fn () => app(ClientMemory::class)->currentFacts($this->client->id)->count()))->toBe(0);
        $this->getJson($this->url.'/memory')->assertOk()->assertJsonPath('data.documents.0.status', 'extracted')->assertJsonCount(0, 'data.assets');
    });

    it('ends needs_manual_text for a scanned PDF and for an image without OCR, then accepts owner text', function (): void {
        config(['orbit.knowledge.tool_dirs' => [engineStub('')]]);
        $scanned = enginePdf('Scan')->json('data.document.id');
        expect(asOwner(fn () => ClientDocument::query()->findOrFail($scanned))->status)->toBe('needs_manual_text');

        $png = UploadedFile::fake()->image('menu.png', 40, 30);
        $img = $this->withHeader('Idempotency-Key', 'img-doc-key')->post($this->url.'/documents', ['title' => 'Photo', 'locale' => 'ckb', 'file' => $png], ['Accept' => 'application/json'])->assertCreated()->json('data.document');
        $row = asOwner(fn () => ClientDocument::query()->findOrFail($img['id']));
        expect($row->status)->toBe('needs_manual_text')->and($row->kind)->toBe('image')->and($row->text_asset_id)->toBeNull()->and($row->status_note)->toContain('No OCR');

        $this->withHeader('Idempotency-Key', 'manual-text-key')->postJson($this->url."/documents/{$img['id']}/text", ['text' => "Phone: 0750 000 0000\nAddress: Salim Street"])
            ->assertCreated()->assertJsonPath('data.document.status', 'extracted')->assertJsonPath('data.document.extractor', 'manual')->assertJsonPath('data.document.proposed_fact_count', 2);
        $this->withHeader('Idempotency-Key', 'manual-text-again')->postJson($this->url."/documents/{$img['id']}/text", ['text' => 'again'])->assertStatus(409);
    });

    it('ends failed when the tool errors and lets the owner retry after installing it', function (): void {
        config(['orbit.knowledge.tool_dirs' => [engineStub('boom', 3)]]);
        $id = enginePdf()->json('data.document.id');
        expect(asOwner(fn () => ClientDocument::query()->findOrFail($id))->status)->toBe('failed');

        config(['orbit.knowledge.tool_dirs' => [engineStub('Owner: Rebin')]]);
        $this->withHeader('Idempotency-Key', 'retry-doc-key')->postJson($this->url."/documents/{$id}/extract")->assertCreated()->assertJsonPath('data.document.status', 'uploaded');
        expect(asOwner(fn () => ClientDocument::query()->findOrFail($id))->status)->toBe('extracted');
        $this->withHeader('Idempotency-Key', 'retry-doc-key2')->postJson($this->url."/documents/{$id}/extract")->assertStatus(409);
    });

    it('is idempotent: a second run, a replayed upload and a duplicate job change nothing', function (): void {
        config(['orbit.knowledge.tool_dirs' => [engineStub('Hours: 9 to 5')]]);
        $file = UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\nsame\n");
        $first = $this->withHeader('Idempotency-Key', 'upload-key-0001')->post($this->url.'/documents', ['title' => 'A', 'locale' => 'en', 'file' => $file], ['Accept' => 'application/json'])->assertCreated()->json('data.document');
        $replay = $this->withHeader('Idempotency-Key', 'upload-key-0001')->post($this->url.'/documents', ['title' => 'A', 'locale' => 'en', 'file' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\nsame\n")], ['Accept' => 'application/json'])->assertOk()->json('data.document');
        expect($replay['id'])->toBe($first['id']);
        $this->withHeader('Idempotency-Key', 'upload-key-0001')->post($this->url.'/documents', ['title' => 'B', 'locale' => 'en', 'file' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\nsame\n")], ['Accept' => 'application/json'])->assertStatus(409);

        ExtractClientDocument::dispatchSync($this->client->id, $first['id']);
        app(ExtractDocument::class)->handle($this->client->id, $first['id']);

        $doc = asOwner(fn () => ClientDocument::query()->findOrFail($first['id']));
        expect($doc->extraction_attempts)->toBe(1)->and($doc->status)->toBe('extracted')
            ->and(asOwner(fn () => ClientAsset::query()->where('kind', 'extracted_text')->count()))->toBe(1)
            ->and(asOwner(fn () => ClientFact::query()->where('source_ref', 'like', 'document:%')->count()))->toBe(1);
    });

    it('rejects local paths, non-documents and read-only users, and keeps documents inside the client', function (): void {
        $this->withHeader('Idempotency-Key', 'bad-doc-key-1')->post($this->url.'/documents', ['title' => 'x', 'locale' => 'en', 'file' => UploadedFile::fake()->createWithContent('x.pdf', 'not a pdf'), 'path' => '/etc/passwd'], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->withHeader('Idempotency-Key', 'bad-doc-key-2')->post($this->url.'/documents', ['title' => 'x', 'locale' => 'en', 'file' => UploadedFile::fake()->createWithContent('x.pdf', 'not a pdf')], ['Accept' => 'application/json'])->assertUnprocessable();
        $id = enginePdf()->json('data.document.id');
        $this->actingAs(asOwner(fn () => User::factory()->role(Role::Owner)->create()));
        $scope = app(DatabaseScope::class);
        expect($scope->runAsClient(ClientId::fromString($this->other->id), fn () => ClientDocument::query()->count()))->toBe(0)
            ->and($scope->runAsClient(ClientId::fromString($this->other->id), fn () => DB::table('client_documents')->where('id', $id)->count()))->toBe(0);
    });
});

describe('glossary and lessons', function (): void {
    it('manages glossary terms with idempotency and one active term per language', function (): void {
        $body = ['term' => 'Qahwa', 'locale' => 'ckb', 'rule' => 'use', 'preferred' => 'قاوە'];
        $g = $this->withHeader('Idempotency-Key', 'glossary-key-1')->postJson($this->url.'/glossary', $body)->assertCreated()->json('data.glossary');
        $this->withHeader('Idempotency-Key', 'glossary-key-1')->postJson($this->url.'/glossary', $body)->assertOk()->assertJsonPath('data.glossary.id', $g['id']);
        $this->withHeader('Idempotency-Key', 'glossary-key-1')->postJson($this->url.'/glossary', $body + ['note' => 'changed'])->assertStatus(409);
        $this->withHeader('Idempotency-Key', 'glossary-key-2')->postJson($this->url.'/glossary', array_replace($body, ['term' => 'QAHWA']))->assertUnprocessable();
        expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::table('glossaries')->insert(['id' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'term' => 'qahwa', 'locale' => 'ckb', 'rule' => 'use', 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]))))
            ->toThrow(QueryException::class);
    });

    it('edits and archives glossary terms and lessons; only the owner approves a lesson once', function (): void {
        $g = $this->withHeader('Idempotency-Key', 'glossary-key-3')->postJson($this->url.'/glossary', ['term' => 'Cafe', 'locale' => 'en', 'rule' => 'avoid'])->json('data.glossary');
        $this->withHeader('Idempotency-Key', 'glossary-key-4')->patchJson($this->url."/glossary/{$g['id']}", ['preferred' => 'Coffee house'])->assertCreated()->assertJsonPath('data.glossary.preferred', 'Coffee house');
        $this->withHeader('Idempotency-Key', 'glossary-key-5')->postJson($this->url."/glossary/{$g['id']}/archive")->assertCreated();

        $l = $this->withHeader('Idempotency-Key', 'lesson-key-0001')->postJson($this->url.'/lessons', ['title' => 'Avoid discounts', 'body' => 'Owner dislikes discount posts.', 'kind' => 'avoid'])->assertCreated()->assertJsonPath('data.lesson.status', 'suspected')->json('data.lesson');
        $this->withHeader('Idempotency-Key', 'lesson-key-0002')->postJson($this->url."/lessons/{$l['id']}/approve")->assertCreated()->assertJsonPath('data.lesson.status', 'approved');
        $this->withHeader('Idempotency-Key', 'lesson-key-0003')->patchJson($this->url."/lessons/{$l['id']}", ['title' => 'Changed'])->assertStatus(409);
        $memory = $this->getJson($this->url.'/memory')->json('data');
        expect($memory['glossary'])->toBe([])->and(array_column($memory['lessons'], 'id'))->toBe([$l['id']]);
        $this->withHeader('Idempotency-Key', 'lesson-key-0004')->postJson($this->url.'/lessons', ['title' => 'x', 'body' => 'y', 'kind' => 'nope'])->assertUnprocessable();
    });

    it('isolates glossary, lessons, documents and embeddings by client under RLS', function (): void {
        $this->withHeader('Idempotency-Key', 'glossary-key-6')->postJson($this->url.'/glossary', ['term' => 'Secret', 'locale' => 'en', 'rule' => 'use']);
        $this->withHeader('Idempotency-Key', 'lesson-key-0005')->postJson($this->url.'/lessons', ['title' => 'Secret', 'body' => 'b', 'kind' => 'do']);
        enginePdf();
        $scope = app(DatabaseScope::class);
        foreach (['glossaries', 'lessons', 'client_documents', 'embeddings'] as $table) {
            expect($scope->runAsClient(ClientId::fromString($this->other->id), fn () => DB::table($table)->count()))->toBe(0, $table);
            expect(DB::table($table)->count())->toBe(0, "{$table} without scope");
        }
        expect(fn () => $scope->runAsClient(ClientId::fromString($this->other->id), fn () => DB::transaction(fn () => DB::table('glossaries')->insert(['id' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'term' => 'x', 'locale' => 'en', 'rule' => 'use', 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]))))
            ->toThrow(QueryException::class);
    });
});

describe('embeddings provider', function (): void {
    it('reports not_configured without a key, writes nothing and sends nothing', function (): void {
        config(['orbit.knowledge.openai_api_key' => null]);
        engineFact($this->client->id, 'Cafe', 'drink', 'coffee');
        $provider = app(EmbeddingProvider::class);
        expect($provider)->toBeInstanceOf(NotConfiguredEmbeddingProvider::class)->and($provider->status()['state'])->toBe('not_configured');

        $r = app(IndexEmbeddings::class)->handle($this->client->id);

        expect($r)->toMatchArray(['status' => 'not_configured', 'written' => 0])->and(asOwner(fn () => DB::table('embeddings')->count()))->toBe(0);
        Http::assertNothingSent();
        $memory = $this->getJson($this->url.'/memory')->json('data');
        expect($memory['engine']['embedding_provider']['status'])->toBe('not_configured')->and($memory['coverage']['semantic_search'])->toBe('not_available');
        $this->artisan('orbit:knowledge:embed', ['client' => $this->client->id])->expectsOutputToContain('not_configured')->assertSuccessful();
    });

    it('stays not_configured when a key exists but OpenAI billing is not enabled', function (): void {
        config(['orbit.knowledge.openai_api_key' => 'sk-test-not-real', 'orbit.billing.providers.openai' => false]);

        expect(app(EmbeddingProvider::class))->toBeInstanceOf(NotConfiguredEmbeddingProvider::class);
        config(['orbit.billing.providers.openai' => true]);
        expect(app(EmbeddingProvider::class))->toBeInstanceOf(OpenAiEmbeddingProvider::class);
    });

    it('the OpenAI adapter sends the key as a bearer token and validates the answer', function (): void {
        Http::fake(['api.openai.com/v1/embeddings' => Http::sequence()
            ->push(['data' => [['index' => 0, 'embedding' => array_fill(0, 1536, 0.5)]], 'usage' => ['total_tokens' => 7]])
            ->push(['data' => [['index' => 0, 'embedding' => [0.1]]]])]);
        $r = (new OpenAiEmbeddingProvider('sk-test-not-real'))->embed(['hello']);

        expect($r['input_tokens'])->toBe(7)->and($r['vectors'][0])->toHaveCount(1536);
        Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer sk-test-not-real') && $req['model'] === 'text-embedding-3-small');
        expect(fn () => (new OpenAiEmbeddingProvider('sk-test-not-real'))->embed(['hello']))->toThrow(RuntimeException::class, 'dimension');
    });

    it('with a ready provider writes unique vectors and records the estimated cost through RecordCost once', function (): void {
        app()->instance(EmbeddingProvider::class, $provider = fakeProvider());
        engineFact($this->client->id, 'Cafe', 'drink', 'coffee');
        engineFact($this->client->id, 'Cafe', 'drink', 'tea');

        expect(app(IndexEmbeddings::class)->handle($this->client->id))->toMatchArray(['status' => 'ready', 'written' => 2]);
        expect(app(IndexEmbeddings::class)->handle($this->client->id)['written'])->toBe(0);
        expect(asOwner(fn () => DB::table('embeddings')->count()))->toBe(2);
        $ledger = asOwner(fn () => DB::table('cost_ledger')->where('operation', 'embedding')->get());
        expect($ledger)->toHaveCount(1)->and($ledger[0]->provider)->toBe('openai')->and($ledger[0]->input_tokens)->toBe(20);
        $hnsw = DB::selectOne("select indexdef from pg_indexes where indexname = 'embeddings_hnsw'");
        expect($hnsw->indexdef)->toContain('hnsw')->toContain('vector_cosine_ops');
    });
});

describe('hybrid knowledge_search', function (): void {
    beforeEach(function (): void {
        $this->jwt = tokenFor($this->client, [CapabilityScope::ContextRead, CapabilityScope::KnowledgeRead], 'researcher');
        config(['orbit.knowledge.openai_api_key' => null]);
    });

    it('falls back to full text and labels semantic not_available, with fused scores and ranks', function (): void {
        $a = engineFact($this->client->id, 'Cafe', 'menu', 'Kurdish coffee and baklava');
        $b = engineFact($this->client->id, 'Cafe', 'hours', 'coffee until midnight, coffee');
        engineFact($this->client->id, 'Cafe', 'parking', 'free parking');

        $data = engineSearch($this->jwt, ['query' => 'coffee', 'filters' => ['kinds' => ['fact']]])->assertOk()->json('data');

        expect($data['coverage'])->toMatchArray(['facts' => 'approved_current_full_text', 'semantic' => 'not_available', 'semantic_search' => 'not_available', 'stale' => 'excluded'])
            ->and(array_column($data['hits'], 'id'))->toEqualCanonicalizing([$a->id, $b->id]);
        expect($data['hits'][0]['score'])->toBeFloat()->and($data['hits'][0]['ranks'])->toBe(['full_text' => 1, 'semantic' => null]);
    });

    it('adds semantic ranking when vectors exist and fuses it with full text', function (): void {
        app()->instance(EmbeddingProvider::class, $provider = fakeProvider());
        $coffee = engineFact($this->client->id, 'Cafe', 'drink', 'coffee');
        $tea = engineFact($this->client->id, 'Cafe', 'drink', 'tea special');
        $other = engineFact($this->client->id, 'Cafe', 'parking', 'free parking beverage');
        app(IndexEmbeddings::class)->handle($this->client->id);

        $data = engineSearch($this->jwt, ['query' => 'beverage', 'filters' => ['kinds' => ['fact']]])->assertOk()->json('data');

        expect($data['coverage'])->toMatchArray(['facts' => 'approved_current_hybrid', 'semantic' => 'available']);
        $ids = array_column($data['hits'], 'id');
        // "parking beverage" matches the word and (semantically) the beverage axis is shared by coffee: it wins by RRF.
        expect($ids)->toBe([$other->id, $coffee->id, $tea->id]);
        expect($data['hits'][0]['ranks']['full_text'])->toBe(1);
        $cost = asOwner(fn () => DB::table('cost_ledger')->where('operation', 'embedding')->count());
        expect($cost)->toBe(2);
    });

    it('applies the deterministic filters before ranking: unapproved, expired, stale, future and superseded never appear', function (): void {
        $ok = engineFact($this->client->id, 'Cafe', 'price', 'espresso price current');
        engineFact($this->client->id, 'Cafe', 'p2', 'espresso suspected', ['status' => 'suspected', 'approved_by' => null, 'approved_at' => null]);
        $expired = engineFact($this->client->id, 'Cafe', 'p3', 'espresso expired', ['valid_from' => now()->subDays(10), 'valid_to' => now()->subDay()]);
        $old = engineFact($this->client->id, 'Cafe', 'p4', 'espresso unverified', ['checked_at' => now()->subDays(120)]);
        engineFact($this->client->id, 'Cafe', 'p5', 'espresso future', ['valid_from' => now()->addDay()]);
        $v1 = engineFact($this->client->id, 'Cafe', 'p6', 'espresso old version');
        engineFact($this->client->id, 'Cafe', 'p6', 'espresso new version', ['lineage_id' => $v1->lineage_id, 'version' => 2, 'parent_id' => $v1->id]);

        $default = engineSearch($this->jwt, ['query' => 'espresso', 'k' => 20, 'filters' => ['kinds' => ['fact']]])->json('data.hits');
        $names = array_column(array_column($default, 'fields'), 'value');
        expect($names)->toEqualCanonicalizing(['espresso price current', 'espresso new version'])->and($default[0])->not->toHaveKey('stale');

        $flagged = engineSearch($this->jwt, ['query' => 'espresso', 'k' => 20, 'filters' => ['kinds' => ['fact'], 'include_stale' => true]])->assertOk()->json('data');
        $byValue = collect($flagged['hits'])->keyBy('fields.value');
        expect($flagged['coverage']['stale'])->toBe('flagged')
            ->and($byValue->keys()->all())->toEqualCanonicalizing(['espresso price current', 'espresso new version', 'espresso expired', 'espresso unverified'])
            ->and([$byValue['espresso expired']['stale'], $byValue['espresso expired']['stale_reason']])->toBe([true, 'expired'])
            ->and($byValue['espresso unverified']['stale_reason'])->toBe('unverified_age')
            ->and($byValue['espresso price current']['stale'])->toBeFalse();
        expect($ok->id)->not->toBe($expired->id)->and($old->id)->not->toBe($v1->id);
    });

    it('never returns another client\'s facts or vectors', function (): void {
        app()->instance(EmbeddingProvider::class, fakeProvider());
        engineFact($this->other->id, 'Rival', 'drink', 'coffee secret recipe');
        engineFact($this->client->id, 'Cafe', 'drink', 'coffee mine');
        app(IndexEmbeddings::class)->handle($this->other->id);
        app(IndexEmbeddings::class)->handle($this->client->id);

        $hits = engineSearch($this->jwt, ['query' => 'coffee', 'filters' => ['kinds' => ['fact']]])->json('data.hits');

        expect(array_column(array_column($hits, 'fields'), 'value'))->toBe(['coffee mine']);
    });
});
