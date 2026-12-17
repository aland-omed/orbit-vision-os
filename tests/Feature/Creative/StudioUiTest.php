<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';
require_once __DIR__.'/../../Support/designer.php';

use App\Modules\Creative\Http\ArchiveController;
use App\Modules\Director\Application\DirectorCards;
use App\Modules\Director\Domain\DirectorCardSchema;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * p3.studio_ui: the design preview on the graphic approval card, the archive read and the asset history. Rows come
 * from the real W6 flow driven by the designer helpers (render service faked at the HTTP boundary).
 */

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->agent = fakeAgent();
    rvLoad();
    $this->client = makeClient('Rojhalat Kitchen');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    config(['orbit.render.asset_origin' => 'https://orbit.example']);
    dsTemplate();
});

describe('the design preview on the approval card', function (): void {
    it('builds a schema-valid design body for a graphic approval and null for others', function (): void {
        [, $approval, $graphic, $spec] = dsGraphicToGate($this, 'ui-card');
        $body = asOwner(fn (): array => DirectorCards::approvalBody($approval, $this->owner));
        $card = ['card_id' => (string) Str::uuid7(), 'type' => 'approval', 'turn_id' => (string) Str::uuid7(), 'created_at' => '2026-11-03T10:00:00.000000Z', 'source' => ['tool' => 'approval_request']] + $body;
        expect(DirectorCardSchema::validate($card))->toBe([]);
        $d = $body['design'];
        expect($d)->toMatchArray(['artifact_id' => $graphic, 'kind' => 'graphic', 'version' => 1, 'caption' => 'Lunch is served'])
            ->and($d['slides'])->toHaveCount(1)->and($d['slides'][0]['artifact_id'])->toBe($spec)
            ->and($d['slides'][0]['qa']['status'])->toBe('pass')
            // two locales, two sizes
            ->and($d['slides'][0]['sizes'])->toHaveCount(4)
            ->and($d['slides'][0]['sizes'][0])->toHaveKeys(['locale', 'size', 'asset_id', 'width_px', 'height_px'])
            ->and($d['slides'][0])->not->toHaveKey('template_commit');
        $this->actingAs($this->owner)->get("/api/v1/studio/assets/{$d['slides'][0]['sizes'][0]['asset_id']}/image")->assertOk();

        $card['design'] = null;
        expect(DirectorCardSchema::validate($card))->toBe([]);
        $card['design'] = $d;
        $card['design']['extra'] = 1;
        expect(DirectorCardSchema::validate($card))->not->toBe([]);
    });
});

describe('the archive', function (): void {
    it('is empty without decided graphics and refuses guests', function (): void {
        $this->getJson('/api/v1/studio/archive')->assertUnauthorized();
        $this->actingAs($this->owner)->getJson('/api/v1/studio/archive')->assertOk()->assertJsonPath('data.clients', []);
        // A graphic still waiting for its decision is in the Studio, not the archive.
        dsGraphicToGate($this, 'ui-pending');
        $this->actingAs($this->owner)->getJson('/api/v1/studio/archive')->assertOk()->assertJsonPath('data.clients', []);
    });

    it('lists approved and rejected versions per client with sizes and QA status, and the asset history', function (): void {
        $this->getJson('/api/v1/studio/assets/'.(string) Str::uuid7().'/history')->assertUnauthorized();
        [, $approval, $graphic, $spec] = dsGraphicToGate($this, 'ui-arch');
        dsDecide($this, $approval, 'approve', 'arch-1')->assertOk();
        $set = $this->actingAs($this->owner)->postJson('/api/v1/export-sets', ['artifact_id' => $graphic, 'platform_spec' => 'instagram_feed'])->assertCreated()->json('data');

        $page = $this->actingAs($this->owner)->getJson('/api/v1/studio/archive')->assertOk()->json('data');
        expect($page['clients'])->toHaveCount(1)->and($page['clients'][0])->toMatchArray(['client_name' => 'Rojhalat Kitchen']);
        $g = $page['clients'][0]['graphics'][0];
        expect($g)->toMatchArray(['kind' => 'graphic', 'latest_status' => 'approved'])->and($g['versions'])->toHaveCount(1);
        $v = $g['versions'][0];
        expect($v)->toMatchArray(['artifact_id' => $graphic, 'version' => 1, 'status' => 'approved', 'caption' => 'Lunch is served'])
            ->and($v['slides'][0]['template_commit'])->toBe(DS_COMMIT)->and($v['slides'][0]['qa']['status'])->toBe('pass')
            ->and($v['slides'][0]['sizes'])->toHaveCount(4);

        $asset = $v['slides'][0]['sizes'][0]['asset_id'];
        $h = $this->actingAs($this->owner)->getJson("/api/v1/studio/assets/{$asset}/history")->assertOk()->json('data');
        expect($h['asset'])->toMatchArray(['id' => $asset, 'kind' => 'rendered_graphic'])
            ->and($h['origin']['type'])->toBe('render')->and($h['origin']['render_job'])->toMatchArray(['mode' => 'compose', 'template_commit' => DS_COMMIT, 'design_spec_artifact_id' => $spec])
            ->and($h['origin']['generation'])->toBeNull()
            ->and(array_column($h['used_in'], 'artifact_id'))->toBe([$graphic])
            ->and(array_column($h['exports'], 'id'))->toContain($set['id'])
            ->and($h['ancestors'])->toBe([]);
        $this->actingAs($this->owner)->getJson('/api/v1/studio/assets/'.(string) Str::uuid7().'/history')->assertNotFound();
    });

    it('follows the reference chain of a generated image and says plainly when an asset has none', function (): void {
        $ref = dsAsset($this, 'image', 'approved');
        $gen = dsAsset($this, 'generated_image', 'review_pending');
        $run = dsStart('graphic', $this->client, 'ui-chain');
        $step = rvStep($run, 'design_spec');
        asOwner(fn () => DB::table('generated_images')->insert([
            'id' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'run_id' => $run->id, 'step_id' => $step->id, 'operation' => 'image.edit', 'model' => 'gpt-image-2', 'size' => '1024x1024',
            'quality' => 'low', 'background' => 'auto', 'prompt_sha256' => str_repeat('a', 64), 'prompt_text' => 'warm light', 'reference_asset_ids' => json_encode([$ref]), 'asset_ids' => json_encode([$gen]),
            'images' => 1, 'input_tokens' => 1, 'output_tokens' => 1, 'usd_estimate' => '0.01', 'moderation' => json_encode(['flagged' => false]), 'idempotency_key' => 'chain-1',
            'request_hash' => str_repeat('b', 64), 'created_at' => now(),
        ]));
        $h = $this->actingAs($this->owner)->getJson("/api/v1/studio/assets/{$gen}/history")->assertOk()->json('data');
        expect($h['origin']['type'])->toBe('generation')->and($h['origin']['generation'])->toMatchArray(['operation' => 'image.edit', 'model' => 'gpt-image-2', 'reference_asset_ids' => [$ref]])
            ->and($h['ancestors'])->toHaveCount(1)->and($h['ancestors'][0])->toMatchArray(['asset_id' => $ref, 'relation' => 'reference'])
            ->and($h['used_in'])->toBe([])->and($h['exports'])->toBe([]);
        $plain = $this->actingAs($this->owner)->getJson("/api/v1/studio/assets/{$ref}/history")->assertOk()->json('data');
        expect($plain['origin'])->toBe(['type' => 'upload', 'render_job' => null, 'generation' => null])->and($plain['ancestors'])->toBe([]);
    });

    it('sees only the caller\'s clients under row-level security', function (): void {
        [, $approval] = dsGraphicToGate($this, 'ui-rls');
        dsDecide($this, $approval, 'revise', 'rls-1')->assertOk();
        $other = makeClient('Other Co');
        $scope = app(DatabaseScope::class);
        $count = $scope->runAsClient(ClientId::fromString($other->id), fn (): int => count(app(ArchiveController::class)->index()->getData(true)['data']['clients']));
        expect($count)->toBe(0);
        $page = $this->actingAs($this->owner)->getJson('/api/v1/studio/archive')->assertOk()->json('data');
        expect($page['clients'][0]['graphics'][0]['latest_status'])->toBe('rejected');
    });
});
