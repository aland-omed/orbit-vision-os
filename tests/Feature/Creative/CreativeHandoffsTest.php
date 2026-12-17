<?php

declare(strict_types=1);

use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->withHeader('Accept', 'application/json');
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->client = makeClient('Creative client');
    $this->url = "/api/v1/clients/{$this->client->id}/creative";
    $this->input = ['title' => 'New product', 'brief' => 'An image with soft daylight.', 'brand_kit' => 'Muted blue, no logo or text.'];
});

it('prepares an idempotent owner handoff with approved references and no model or cost claim', function (): void {
    $make = fn () => $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'prepare-key-1')->post($this->url, $this->input + [
        'references' => [UploadedFile::fake()->image('reference.png', 100, 80)], 'references_approved' => '1',
    ]);
    $first = $make()->assertCreated()->assertJsonPath('data.handoff.mode', 'human_assisted')->assertJsonPath('data.handoff.status', 'awaiting_owner');
    $id = $first->json('data.handoff.id');
    $again = $make()->assertCreated();
    expect($again->json('data.handoff.id'))->toBe($id)
        ->and($first->json('data.handoff.references.0.approved_by'))->toBe($this->owner->id)
        ->and(asOwner(fn () => CostLedgerEntry::query()->count()))->toBe(0);
    $this->get($this->url."/{$id}/brief")->assertOk()->assertHeader('content-type', 'text/plain; charset=UTF-8')->assertSee('No model has been invoked by Orbit.');
    $this->get($this->url."/{$id}/references/0")->assertOk()->assertHeader('content-type', 'image/png');
    $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'data.handoffs');
    Http::assertNothingSent();
});

it('rejects changed prepare content with the same idempotency key', function (): void {
    $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'prepare-key-2')->postJson($this->url, $this->input)->assertCreated();
    $this->postJson($this->url, array_replace($this->input, ['brief' => 'Changed']))->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
});

it('imports immutable review-pending versions with normalized hashes and honest provenance', function (): void {
    $id = $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'prepare-key-3')->postJson($this->url, $this->input)->json('data.handoff.id');
    $make = fn () => ['image' => UploadedFile::fake()->image('output.jpg', 120, 90), 'provenance_note' => 'Created interactively in Codex; first draft.', 'owner_confirms_codex' => '1'];
    $res = $this->withHeader('Idempotency-Key', 'import-key-1')->post($this->url."/{$id}/outputs", $make())->assertCreated()
        ->assertJsonPath('data.handoff.outputs.0.status', 'review_pending')->assertJsonPath('data.handoff.outputs.0.source', 'owner_declared_codex_interactive');
    expect($res->json('data.handoff.outputs.0.sha256'))->toHaveLength(64)
        ->and($res->json('data.handoff.outputs.0.original_sha256'))->toHaveLength(64);
    $this->post($this->url."/{$id}/outputs", $make())->assertCreated()->assertJsonCount(1, 'data.handoff.outputs');
    $this->post($this->url."/{$id}/outputs", array_replace($make(), ['provenance_note' => 'Changed']))->assertStatus(409);
    $this->withHeader('Idempotency-Key', 'import-key-2')->post($this->url."/{$id}/outputs", $make())->assertCreated()->assertJsonCount(2, 'data.handoff.outputs');
    $this->get($this->url."/{$id}/outputs/1")->assertOk()->assertHeader('content-type', 'image/png')->assertHeader('x-content-type-options', 'nosniff');
    $this->get($this->url."/{$id}/outputs/9")->assertNotFound();
    Http::assertNothingSent();
});

it('rejects mismatched client and workflow relationships', function (): void {
    $other = makeClient('Other client');
    $otherRun = makeRun($other);
    $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'prepare-key-4')->postJson($this->url, $this->input + ['run_id' => $otherRun->id])->assertUnprocessable();
    $run = makeRun($this->client);
    $step = asOwner(fn () => RunStep::query()->create(['run_id' => $otherRun->id, 'key' => 'work', 'role_key' => 'designer', 'status' => 'queued']));
    $this->postJson($this->url, $this->input + ['run_id' => $run->id, 'step_id' => $step->id])->assertUnprocessable();
    $ownStep = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'work', 'role_key' => 'designer', 'status' => 'queued']));
    $this->postJson($this->url, $this->input + ['run_id' => $run->id, 'step_id' => $ownStep->id])->assertCreated()->assertJsonPath('data.handoff.step_id', $ownStep->id);
});

it('enforces owner access and client scope on every private download and import', function (): void {
    $id = $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'prepare-key-5')->postJson($this->url, $this->input)->json('data.handoff.id');
    $other = makeClient('Other client');
    $this->getJson("/api/v1/clients/{$other->id}/creative/{$id}/brief")->assertNotFound();
    $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
    $this->actingAs($producer)->getJson($this->url)->assertForbidden();
    $this->getJson($this->url."/{$id}/brief")->assertForbidden();
    $this->postJson($this->url, $this->input)->assertForbidden();
});

it('requires reference approval and rejects HTML SVG malformed images and local paths', function (): void {
    $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'prepare-key-6')->post($this->url, $this->input + ['references' => [UploadedFile::fake()->image('x.png')]])->assertUnprocessable();
    foreach (['<svg xmlns="http://www.w3.org/2000/svg"/>', '<html>not image</html>', "\x89PNG\r\n\x1a\nmalformed"] as $bytes) {
        $this->post($this->url, $this->input + ['references' => [UploadedFile::fake()->createWithContent('image.png', $bytes)], 'references_approved' => '1'])->assertUnprocessable();
    }
    $this->postJson($this->url, $this->input + ['local_path' => '/private/secret.png'])->assertUnprocessable();
    $this->postJson($this->url, $this->input + ['operation' => 'template'])->assertStatus(409)->assertJsonPath('error.code', 'creative_code_unavailable');
});

it('rejects oversized dimensions and canonicalizes upper-case client identifiers', function (): void {
    $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'prepare-key-7')->post($this->url, $this->input + ['references' => [UploadedFile::fake()->image('wide.png', 8193, 1)], 'references_approved' => '1'])->assertUnprocessable();
    $upper = '/api/v1/clients/'.strtoupper($this->client->id).'/creative';
    $id = $this->postJson($upper, $this->input)->assertCreated()->assertJsonPath('data.handoff.client_id', $this->client->id)->json('data.handoff.id');
    $this->get($upper.'/'.strtoupper($id).'/brief')->assertOk();
    $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'data.handoffs');
});

it('pins approved memory versions in the brief and preserves the snapshot on replay', function (): void {
    $factsUrl = "/api/v1/clients/{$this->client->id}/facts";
    $fact = ['subject' => 'Cafe', 'attribute' => 'opening_hours', 'value' => 'Nine to five', 'locale' => 'en', 'source_ref' => 'Owner interview', 'checked_at' => now()->toIso8601String()];
    $first = $this->actingAs($this->owner)->postJson($factsUrl, $fact, ['Idempotency-Key' => 'snapshot-fact-1'])->assertCreated()->json('data.fact');
    $this->postJson($factsUrl.'/'.$first['id'].'/approve', ['expected_version' => 1], ['Idempotency-Key' => 'snapshot-approve-1'])->assertCreated();
    $prepared = $this->postJson($this->url, $this->input, ['Idempotency-Key' => 'snapshot-brief-1'])->assertCreated();
    $id = $prepared->json('data.handoff.id');
    $prepared->assertJsonPath('data.handoff.knowledge_snapshot.facts.0.id', $first['id']);
    $second = $this->postJson($factsUrl, array_replace($fact, ['parent_id' => $first['id'], 'value' => 'Ten to six']), ['Idempotency-Key' => 'snapshot-fact-2'])->assertCreated()->json('data.fact');
    $this->postJson($factsUrl.'/'.$second['id'].'/approve', ['expected_version' => 2], ['Idempotency-Key' => 'snapshot-approve-2'])->assertCreated();
    $this->postJson($this->url, $this->input, ['Idempotency-Key' => 'snapshot-brief-1'])->assertCreated()->assertJsonPath('data.handoff.knowledge_snapshot.facts.0.id', $first['id']);
    $this->get($this->url."/{$id}/brief")->assertOk()->assertSee($first['id'])->assertDontSee($second['id']);
    $this->postJson($this->url, $this->input, ['Idempotency-Key' => 'snapshot-brief-2'])->assertCreated()->assertJsonPath('data.handoff.knowledge_snapshot.facts.0.id', $second['id']);
    Http::assertNothingSent();
});
