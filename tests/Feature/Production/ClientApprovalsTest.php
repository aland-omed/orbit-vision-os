<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/production.php';

use App\Modules\ClientApprovals\Infrastructure\ReviewPackItem;
use App\Modules\Clients\Infrastructure\ClientMember;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Knowledge\Infrastructure\Lesson;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->withHeader('Accept', 'application/json');
    $this->owner = pdUser(Role::Owner, 'Owner');
    $this->producer = pdUser(Role::Producer, 'Producer');
    $this->clientA = makeClient('Client A');
    $this->clientB = makeClient('Client B');
    $this->viewerA = pdUser(Role::ClientViewer, 'Viewer A');
    $this->viewerB = pdUser(Role::ClientViewer, 'Viewer B');
    $this->readerA = pdUser(Role::ClientViewer, 'Reader A');
    asOwner(function (): void {
        ClientMember::query()->create(['client_id' => $this->clientA->id, 'user_id' => $this->viewerA->id, 'can_approve' => true]);
        ClientMember::query()->create(['client_id' => $this->clientA->id, 'user_id' => $this->readerA->id, 'can_approve' => false]);
        ClientMember::query()->create(['client_id' => $this->clientB->id, 'user_id' => $this->viewerB->id, 'can_approve' => true]);
    });
    $this->copyA = pdArtifact($this->clientA, $this->owner, 'copy', ['caption' => 'Fresh coffee, every morning', 'hook' => 'Wake up'], 'localizer', 'approved', 'Morning copy');
    $this->scriptA = pdArtifact($this->clientA, $this->owner, 'script', ['scenes' => []], 'writer', 'approved', 'Reel script');
    $this->copyB = pdArtifact($this->clientB, $this->owner, 'copy', ['caption' => 'B only'], 'localizer', 'approved', 'B copy');
});

function raPost(object $as, string $url, array $body = [], ?string $key = null): TestResponse
{
    return test()->actingAs($as)->postJson($url, $body, ['Idempotency-Key' => $key ?? 'ra-'.bin2hex(random_bytes(6))]);
}

/** @return array{0: string, 1: list<string>} pack id and item ids */
function raSentPack(object $t, array $artifacts, ?object $client = null): array
{
    $client ??= $t->clientA;
    $pack = raPost($t->producer, "/api/v1/clients/{$client->id}/review-packs", ['title' => 'Week 46', 'artifact_ids' => $artifacts])->assertCreated()->json('data.pack');
    raPost($t->producer, "/api/v1/clients/{$client->id}/review-packs/{$pack['id']}/send")->assertOk()->assertJsonPath('data.pack.status', 'sent');

    return [$pack['id'], array_column($pack['items'], 'id')];
}

describe('review pack builder', function (): void {
    it('builds a pack only from approved, client-reviewable artifacts of that client', function (): void {
        $draft = pdArtifact($this->clientA, $this->owner, 'copy', ['caption' => 'x'], 'localizer', 'draft');
        $memo = pdArtifact($this->clientA, $this->owner, 'research_memo', ['x' => 1], 'researcher');
        $url = "/api/v1/clients/{$this->clientA->id}/review-packs";
        raPost($this->producer, $url, ['title' => 'P', 'artifact_ids' => [$draft]])->assertStatus(422)->assertJsonPath('error.code', 'not_reviewable');
        raPost($this->producer, $url, ['title' => 'P', 'artifact_ids' => [$memo]])->assertStatus(422)->assertJsonPath('error.code', 'not_reviewable');
        raPost($this->producer, $url, ['title' => 'P', 'artifact_ids' => [$this->copyB]])->assertStatus(422)->assertJsonPath('error.code', 'invalid_input');
        $key = 'ra-build-key-1';
        $first = raPost($this->producer, $url, ['title' => 'Week 46', 'artifact_ids' => [$this->copyA, $this->scriptA]], $key)->assertCreated()->assertJsonPath('data.pack.status', 'draft')->assertJsonCount(2, 'data.pack.items');
        raPost($this->producer, $url, ['title' => 'Week 46', 'artifact_ids' => [$this->copyA, $this->scriptA]], $key)->assertOk()->assertJsonPath('data.pack.id', $first->json('data.pack.id'));
        raPost($this->producer, $url, ['title' => 'Other', 'artifact_ids' => [$this->copyA]], $key)->assertStatus(409);
        expect(asOwner(fn () => ReviewPackItem::query()->count()))->toBe(2);
        // A draft pack is not visible to the client.
        $this->actingAs($this->viewerA)->getJson('/api/v1/portal/review-packs')->assertOk()->assertJsonCount(0, 'data.packs');
    });

    it('is staff work: a client viewer cannot build or send', function (): void {
        raPost($this->viewerA, "/api/v1/clients/{$this->clientA->id}/review-packs", ['title' => 'P', 'artifact_ids' => [$this->copyA]])->assertForbidden();
    });
});

describe('client viewer screens', function (): void {
    it('shows a viewer only their own client\'s sent packs', function (): void {
        raSentPack($this, [$this->copyA, $this->scriptA]);
        raSentPack($this, [$this->copyB], $this->clientB);
        $a = $this->actingAs($this->viewerA)->getJson('/api/v1/portal/review-packs')->assertOk()->assertJsonCount(1, 'data.packs');
        expect($a->json('data.packs.0.client_id'))->toBe($this->clientA->id)->and(collect($a->json('data.packs.0.items'))->pluck('title')->sort()->values()->all())->toBe(['Morning copy', 'Reel script'])
            ->and(collect($a->json('data.packs.0.items'))->firstWhere('kind', 'copy')['preview']['caption'])->toBe('Fresh coffee, every morning');
        $b = $this->actingAs($this->viewerB)->getJson('/api/v1/portal/review-packs')->assertOk()->assertJsonCount(1, 'data.packs');
        expect($b->json('data.packs.0.items.0.title'))->toBe('B copy');
    });

    it('enforces client isolation in Postgres: a viewer cannot read or change another client\'s rows', function (): void {
        [, $itemsA] = raSentPack($this, [$this->copyA]);
        [, $itemsB] = raSentPack($this, [$this->copyB], $this->clientB);
        $scope = app(DatabaseScope::class);
        $asViewerA = fn (callable $q) => $scope->runAsUser($this->viewerA->id, fn () => $scope->runAsClient(ClientId::fromString($this->clientA->id), $q));
        expect($asViewerA(fn () => DB::table('review_pack_items')->pluck('id')->all()))->toBe($itemsA)
            ->and($asViewerA(fn () => DB::table('review_packs')->count()))->toBe(1)
            ->and($asViewerA(fn () => DB::table('artifacts')->where('client_id', $this->clientB->id)->count()))->toBe(0)
            ->and($asViewerA(fn () => DB::table('lessons')->count()))->toBe(0);
        expect(fn () => $asViewerA(fn () => DB::transaction(fn () => DB::table('review_pack_items')->insert(['id' => (string) Str::uuid7(), 'client_id' => $this->clientB->id, 'pack_id' => DB::table('review_packs')->value('id'), 'artifact_id' => $this->copyB, 'artifact_version' => 1, 'created_at' => now(), 'updated_at' => now()]))))->toThrow(QueryException::class);
        // And through the API.
        raPost($this->viewerA, "/api/v1/portal/review-pack-items/{$itemsB[0]}/decision", ['decision' => 'approve'])->assertNotFound();
        expect(asOwner(fn () => ReviewPackItem::query()->findOrFail($itemsB[0])->status))->toBe('pending');
    });

    it('records an approval against the artifact version and closes the pack when all items are decided', function (): void {
        [$pack, $items] = raSentPack($this, [$this->copyA, $this->scriptA]);
        $url = fn (string $id) => "/api/v1/portal/review-pack-items/{$id}/decision";
        $first = raPost($this->viewerA, $url($items[0]), ['decision' => 'approve'], 'ra-decide-key-1')->assertOk()->assertJsonPath('data.item.status', 'approved');
        raPost($this->viewerA, $url($items[0]), ['decision' => 'approve'], 'ra-decide-key-1')->assertOk()->assertJsonPath('data.item.id', $first->json('data.item.id'));
        raPost($this->viewerA, $url($items[0]), ['decision' => 'reject', 'reason_code' => 'off_brand', 'note' => 'No'], 'ra-decide-key-2')->assertStatus(409)->assertJsonPath('error.code', 'item_decided');
        expect(asOwner(fn () => DB::table('review_packs')->where('id', $pack)->value('status')))->toBe('sent');
        raPost($this->viewerA, $url($items[1]), ['decision' => 'approve'])->assertOk();
        $row = asOwner(fn () => ReviewPackItem::query()->findOrFail($items[0]));
        expect(asOwner(fn () => DB::table('review_packs')->where('id', $pack)->value('status')))->toBe('decided')
            ->and($row->decided_by)->toBe($this->viewerA->id)->and($row->artifact_id)->toBe($this->copyA)->and($row->artifact_version)->toBe(1)
            ->and(asOwner(fn () => Event::query()->where('type', 'client_review.decided')->count()))->toBe(2)
            ->and(asOwner(fn () => Lesson::query()->count()))->toBe(0);
        // The decision never changes, not even for the database owner role used by the app.
        expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::table('review_pack_items')->where('id', $items[0])->update(['status' => 'rejected', 'reason_code' => 'other', 'note' => 'x']))))->toThrow(QueryException::class);
    });

    it('needs a structured reason for a rejection and feeds it to lessons as a suspected candidate', function (): void {
        [, $items] = raSentPack($this, [$this->copyA, $this->scriptA]);
        $url = fn (string $id) => "/api/v1/portal/review-pack-items/{$id}/decision";
        raPost($this->viewerA, $url($items[0]), ['decision' => 'reject'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        raPost($this->viewerA, $url($items[0]), ['decision' => 'reject', 'reason_code' => 'made_up', 'note' => 'x'])->assertStatus(422);
        raPost($this->viewerA, $url($items[0]), ['decision' => 'reject', 'reason_code' => 'cultural_fit', 'note' => 'The tone is too casual for our older customers.'])->assertOk()->assertJsonPath('data.item.status', 'rejected')->assertJsonPath('data.item.reason_code', 'cultural_fit');
        raPost($this->viewerA, $url($items[1]), ['decision' => 'revise', 'reason_code' => 'wrong_timing', 'note' => 'Move after Ramadan.'])->assertOk()->assertJsonPath('data.item.status', 'revise_requested');
        $lessons = asOwner(fn () => Lesson::query()->orderBy('created_at')->get());
        expect($lessons)->toHaveCount(2)->and($lessons[0]->status)->toBe('suspected')->and($lessons[0]->kind)->toBe('avoid')->and($lessons[0]->client_id)->toBe($this->clientA->id)
            ->and($lessons[0]->body)->toBe('The tone is too casual for our older customers.')->and($lessons[0]->source_ref)->toBe('review_pack_item:'.$items[0])->and($lessons[0]->title)->toContain('cultural fit')
            ->and($lessons[1]->title)->toContain('wrong timing')->and($lessons[0]->approved_by)->toBeNull();
    });

    it('lets only the client decide: staff and read-only members cannot', function (): void {
        [, $items] = raSentPack($this, [$this->copyA]);
        $url = "/api/v1/portal/review-pack-items/{$items[0]}/decision";
        raPost($this->owner, $url, ['decision' => 'approve'])->assertForbidden();
        raPost($this->producer, $url, ['decision' => 'approve'])->assertForbidden();
        raPost($this->readerA, $url, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->readerA)->getJson('/api/v1/portal/review-packs')->assertOk()->assertJsonCount(1, 'data.packs');
        expect(asOwner(fn () => ReviewPackItem::query()->findOrFail($items[0])->status))->toBe('pending');
    });
});

it('@playwright lets a client viewer approve and reject in the browser', function (): void {
    // See docs/evidence/phase-4/p4.client_approvals/client-approvals.spec.ts; no portal UI exists in this branch.
})->skip('Playwright: the client review page exists (frontend ClientReview), but the browser cannot sign in here.');
