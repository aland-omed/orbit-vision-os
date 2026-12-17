<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';

use App\Modules\Costs\Domain\ImagePricing;
use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Creative\Infrastructure\GeneratedImage;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * p3.image_tool (Laravel side): authorize (billing, validation, approved references, per-step and per-run
 * image budgets), record (assets with provenance, cost through RecordImageCost, idempotency, replay,
 * conflicts) and the signed reference route. The Images API itself is never called here.
 */

beforeEach(function (): void {
    Storage::fake('local');
    config(['orbit.execution_mode' => 'api', 'orbit.billing.providers.openai' => true, 'orbit.budgets.run_image_usd' => '3.00']);
    $this->client = makeClient('Image client');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->run = makeRun($this->client);
    asOwner(fn () => $this->run->forceFill(['budget_usd' => '5.0000'])->save());
    $this->step = imgStep($this->run, '1.000000');
    $this->jwt = imgJwt($this->client, $this->step);
});

function imgStep($run, string $imageBudget, string $key = 'imagery'): RunStep
{
    return asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => $key, 'role_key' => 'designer', 'status' => 'running', 'image_budget_usd' => $imageBudget, 'max_budget_usd' => '1.000000']));
}

function imgJwt($client, RunStep $step, string $budget = '1'): string
{
    return app(IssueCapabilityToken::class)->handle(ClientId::fromString($client->id), 'designer', [CapabilityScope::ImageGenerate], $step->run_id, $step->id, $budget);
}

function imgPng(int $w, int $h): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
    ob_start();
    imagepng($im);

    return (string) ob_get_clean();
}

function imgAsset($t, string $status = 'approved', int $w = 64, int $h = 48, ?string $clientId = null): string
{
    $id = (string) Str::uuid7();
    $png = imgPng($w, $h);
    $clientId ??= $t->client->id;
    $key = "orbit/{$clientId}/image/{$id}.png";
    Storage::disk('local')->put($key, $png);
    asOwner(fn () => ClientAsset::query()->create(['id' => $id, 'client_id' => $clientId, 'storage_key' => $key, 'sha256' => hash('sha256', $png), 'original_sha256' => hash('sha256', $png), 'mime' => 'image/png', 'width' => $w, 'height' => $h,
        'byte_length' => strlen($png), 'provenance_note' => 'Client upload', 'status' => $status, 'kind' => 'image', 'created_by' => $t->owner->id, 'created_at' => CarbonImmutable::now(),
        ...($status === 'approved' ? ['approved_by' => $t->owner->id, 'approved_at' => CarbonImmutable::now()] : [])]));

    return $id;
}

/** @param array<string, mixed> $o */
function imgAuthorize($t, array $o = [], ?string $jwt = null): TestResponse
{
    $body = array_replace(['operation' => 'image.generate', 'model' => 'gpt-image-2.5-flare', 'size' => '1024x1024', 'quality' => 'low', 'background' => 'auto', 'n' => 1, 'prompt_chars' => 100], $o);

    return rvCall('POST', '/internal/v1/images/authorize', $jwt ?? $t->jwt, $body);
}

/** @param array<string, mixed> $o */
function imgRecordBody($t, array $o = []): array
{
    $png = imgPng(16, 12);

    return array_replace_recursive(contractFixture('image_record'), [
        'step_id' => $t->step->id, 'idempotency_key' => 'image:'.$t->step->id.':1',
        'outputs' => [['width' => 16, 'height' => 12, 'sha256' => hash('sha256', $png), 'data_base64' => base64_encode($png)]],
    ], $o);
}

function imgRecord($t, array $body, ?string $jwt = null): TestResponse
{
    return rvCall('POST', '/internal/v1/images/record', $jwt ?? $t->jwt, $body, $body['idempotency_key']);
}

it('answers not_configured in test mode and never authorizes', function (): void {
    config(['orbit.billing.providers.openai' => false]);

    imgAuthorize($this)->assertStatus(409)->assertJsonPath('error.code', 'not_configured');
});

it('authorizes with Laravel\'s own estimate and the remaining budgets', function (): void {
    $r = imgAuthorize($this, ['n' => 2, 'quality' => 'medium', 'model' => 'gpt-image-2.5-sunburst'])->assertOk();

    $expected = (string) ImagePricing::estimate('gpt-image-2.5-sunburst', 'image.generate', '1024x1024', 'medium', 2, 100, 0);
    expect($r->json('data.estimate_usd'))->toBe($expected)
        ->and($r->json('data.step_remaining_usd'))->toBe('1.000000')
        ->and($r->json('data.run_remaining_usd'))->toBe('3.000000')
        ->and($r->json('data.references'))->toBe([]);
});

it('matches the shared estimate and cost cases', function (): void {
    $f = contractFixture('image_estimates');
    foreach ($f['cases'] as $c) {
        expect((string) ImagePricing::estimate($c['model'], $c['operation'], $c['size'], $c['quality'], $c['n'], $c['prompt_chars'], $c['reference_images']))->toBe($c['usd'])
            ->and(ImagePricing::estimateOutputTokens($c['quality'], $c['size'], $c['n']))->toBe($c['output_tokens']);
    }
    foreach ($f['cost_cases'] as $c) {
        $u = $c['usage'];
        expect((string) ImagePricing::cost($u['input_tokens'], $u['output_tokens'], $u['input_text_tokens'] ?? null, $u['input_image_tokens'] ?? null))->toBe($c['usd']);
    }
});

it('refuses invalid inputs', function (array $override, int $status): void {
    imgAuthorize($this, $override)->assertStatus($status);
})->with([
    'n over 3' => [['n' => 4], 422],
    'unknown model' => [['model' => 'dall-e-3'], 422],
    'custom size not a multiple of 16' => [['size' => '1000x1000'], 422],
    'custom size too thin' => [['size' => '3840x1008'], 422],
    'size auto' => [['size' => 'auto'], 422],
    'generate with references' => [['reference_asset_ids' => ['01a19a60-286c-72ab-983e-9f11ae128ea9']], 422],
    'edit without images' => [['operation' => 'image.edit'], 422],
]);

it('accepts a custom size within the documented limits', function (): void {
    imgAuthorize($this, ['size' => '2048x1152'])->assertOk();
});

it('returns signed reference URLs for approved assets and checks the mask size', function (): void {
    $a = imgAsset($this);
    $mask = imgAsset($this, w: 64, h: 48);
    $r = imgAuthorize($this, ['operation' => 'image.edit', 'reference_asset_ids' => [$a], 'mask_asset_id' => $mask])->assertOk();
    $refs = $r->json('data.references');

    expect(array_column($refs, 'role'))->toBe(['image', 'mask'])
        ->and($refs[0]['sha256'])->toBe(hash('sha256', Storage::disk('local')->get("orbit/{$this->client->id}/image/{$a}.png")))
        ->and($refs[0]['url'])->toStartWith("/internal/v1/images/references/{$a}?");

    $wrong = imgAsset($this, w: 32, h: 32);
    imgAuthorize($this, ['operation' => 'image.edit', 'reference_asset_ids' => [$a], 'mask_asset_id' => $wrong])->assertStatus(422);
});

it('refuses unapproved assets and another client\'s assets', function (): void {
    $pending = imgAsset($this, 'review_pending');
    $other = makeClient('Other client');
    $foreign = imgAsset($this, 'approved', 64, 48, $other->id);

    foreach ([$pending, $foreign] as $id) {
        imgAuthorize($this, ['operation' => 'image.edit', 'reference_asset_ids' => [$id]])->assertStatus(404)->assertJsonPath('error.code', 'asset_not_found');
    }
});

it('serves a reference only with the bearer token and a valid unexpired signature for this step', function (): void {
    $a = imgAsset($this);
    $url = imgAuthorize($this, ['operation' => 'image.edit', 'reference_asset_ids' => [$a]])->json('data.references.0.url');

    $ok = test()->flushHeaders()->withToken($this->jwt)->get($url)->assertOk();
    expect($ok->headers->get('X-Content-SHA256'))->toBe(hash('sha256', $ok->getContent()));

    test()->flushHeaders()->withToken($this->jwt)->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();
    test()->flushHeaders()->withToken($this->jwt)->get("/internal/v1/images/references/{$a}?step={$this->step->id}")->assertForbidden();
    test()->flushHeaders()->get($url)->assertUnauthorized();

    // Signed for the right asset but another step: refused even though the signature is valid.
    $other = imgStep($this->run, '1.000000', 'other');
    $signed = URL::temporarySignedRoute('internal.images.reference', now()->addMinute(), ['asset' => $a, 'step' => $other->id], absolute: false);
    test()->flushHeaders()->withToken($this->jwt)->get($signed)->assertForbidden();

    $this->travel(3)->minutes();
    test()->flushHeaders()->withToken($this->jwt)->get($url)->assertForbidden();
});

it('enforces the per-step image budget in Laravel', function (): void {
    $step = imgStep($this->run, '0.010000', 'small');
    $jwt = imgJwt($this->client, $step, '0.01');

    $r = imgAuthorize($this, ['quality' => 'high', 'model' => 'gpt-image-2.5-sunburst'], $jwt)->assertStatus(409);
    expect($r->json('error.code'))->toBe('budget_exceeded')->and($r->json('error.details.scope'))->toBe('step');
});

it('enforces the per-run image budget across steps', function (): void {
    config(['orbit.budgets.run_image_usd' => '0.150000']);
    $first = imgRecord($this, imgRecordBody($this))->assertCreated(); // fixture usage: 0.125060 USD
    expect($first->json('data.usd_estimate'))->toBe('0.125060');

    $step2 = imgStep($this->run, '1.000000', 'second');
    $r = imgAuthorize($this, ['quality' => 'high'], imgJwt($this->client, $step2))->assertStatus(409);
    expect($r->json('error.details.scope'))->toBe('run')->and($r->json('error.details.spent_usd'))->toBe('0.125060');
});

it('records outputs as client assets with provenance and one ledger row', function (): void {
    $a = imgAsset($this);
    $body = imgRecordBody($this, ['operation' => 'image.edit', 'reference_asset_ids' => [$a], 'prompt' => ['ref' => 'design_spec:abc']]);
    $r = imgRecord($this, $body)->assertCreated();

    $asset = asOwner(fn () => ClientAsset::query()->findOrFail($r->json('data.assets.0.asset_id')));
    $gen = asOwner(fn () => GeneratedImage::query()->findOrFail($r->json('data.generation_id')));
    $ledger = asOwner(fn () => CostLedgerEntry::query()->where('idempotency_key', $body['idempotency_key'])->sole());

    // p3.qa: a generated image carries licence fields, so the QA licence check can pass for it.
    expect($asset->license_type)->toBe('ai_generated')->and($asset->license_holder)->toBe(config('orbit.agency.name'))->and($asset->license_basis)->toContain('gpt-image-2.5-flare');
    expect($asset->kind)->toBe('generated_image')->and($asset->status)->toBe('review_pending')->and($asset->created_by)->toBeNull()
        ->and($asset->client_id)->toBe($this->client->id)->and([$asset->width, $asset->height])->toBe([16, 12])
        ->and($asset->provenance_note)->toContain('gpt-image-2.5-flare')->toContain('design_spec:abc')
        ->and(Storage::disk('local')->exists($asset->storage_key))->toBeTrue()
        ->and(hash('sha256', (string) Storage::disk('local')->get($asset->storage_key)))->toBe($asset->sha256)
        ->and([$gen->model, $gen->size, $gen->quality, $gen->prompt_ref, $gen->reference_asset_ids, $gen->moderation['status']])->toBe(['gpt-image-2.5-flare', '1024x1024', 'low', 'design_spec:abc', [$a], 'passed'])
        ->and([$ledger->operation, $ledger->images, $ledger->usd_estimate, $ledger->client_id, $ledger->step_id])->toBe(['image.edit', 1, '0.125060', $this->client->id, $this->step->id])
        ->and($r->json('data.budget.over_budget'))->toBeFalse();
});

it('records Laravel\'s cost from the usage, not the agent\'s figure', function (): void {
    $body = imgRecordBody($this, ['usd_estimate' => '0.000001']);
    imgRecord($this, $body)->assertCreated()->assertJsonPath('data.usd_estimate', '0.125060');
});

it('is idempotent: a replay writes nothing and a changed body conflicts', function (): void {
    $body = imgRecordBody($this);
    $first = imgRecord($this, $body)->assertCreated();
    $again = imgRecord($this, $body)->assertOk();

    expect($again->json('data.replayed'))->toBeTrue()->and($again->json('data.assets'))->toBe($first->json('data.assets'))
        ->and(asOwner(fn () => ClientAsset::query()->where('kind', 'generated_image')->count()))->toBe(1)
        ->and(asOwner(fn () => GeneratedImage::query()->count()))->toBe(1)
        ->and(asOwner(fn () => CostLedgerEntry::query()->count()))->toBe(1)
        ->and(asOwner(fn () => RunStep::query()->findOrFail($this->step->id)->cost_usd))->toBe('0.125060');

    $changed = imgRecordBody($this, ['usage' => ['output_tokens' => 99]]);
    imgRecord($this, $changed)->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
});

it('stores up to three outputs from one call under one cost row', function (): void {
    $pngs = [imgPng(8, 8), imgPng(9, 9), imgPng(10, 10)];
    $outputs = array_map(fn (string $p, int $i): array => ['index' => $i, 'mime' => 'image/png', 'width' => 8 + $i, 'height' => 8 + $i, 'sha256' => hash('sha256', $p), 'data_base64' => base64_encode($p)], $pngs, array_keys($pngs));
    $body = array_replace(imgRecordBody($this), ['images' => 3, 'outputs' => $outputs]);
    $r = imgRecord($this, $body)->assertCreated();

    expect($r->json('data.assets'))->toHaveCount(3)->and(asOwner(fn () => CostLedgerEntry::query()->sole()->images))->toBe(3);
});

it('flags over-budget spend but still records it, then refuses the next call', function (): void {
    $step = imgStep($this->run, '0.100000', 'tight');
    $jwt = imgJwt($this->client, $step, '0.1');
    $body = imgRecordBody($this, ['step_id' => $step->id, 'idempotency_key' => "image:{$step->id}:1"]);
    $r = imgRecord($this, $body, $jwt)->assertCreated();

    expect($r->json('data.budget.over_budget'))->toBeTrue()->and($r->json('data.budget.step_remaining_usd'))->toBe('0.000000');
    imgAuthorize($this, ['quality' => 'low'], $jwt)->assertStatus(409)->assertJsonPath('error.details.scope', 'step');
});

it('refuses a record for another step, a bad output, a stopped step and a missing idempotency match', function (): void {
    $other = imgStep($this->run, '1.000000', 'other');
    imgRecord($this, imgRecordBody($this, ['step_id' => $other->id, 'idempotency_key' => "image:{$other->id}:1"]))->assertStatus(403);

    $bad = imgRecordBody($this);
    $bad['outputs'][0]['sha256'] = str_repeat('a', 64);
    imgRecord($this, $bad)->assertStatus(422);

    $notPng = imgRecordBody($this);
    $notPng['outputs'][0]['data_base64'] = base64_encode('GIF89a not a png');
    imgRecord($this, $notPng)->assertStatus(422);

    $body = imgRecordBody($this);
    rvCall('POST', '/internal/v1/images/record', $this->jwt, $body, 'a-different-key-1')->assertStatus(422);

    asOwner(fn () => RunStep::query()->whereKey($this->step->id)->update(['status' => 'completed']));
    imgRecord($this, imgRecordBody($this))->assertStatus(409)->assertJsonPath('error.code', 'step_not_running');
    expect(asOwner(fn () => CostLedgerEntry::query()->count()))->toBe(0);
});

it('keeps generated assets and generation rows invisible to other clients', function (): void {
    imgRecord($this, imgRecordBody($this))->assertCreated();
    $other = makeClient('Spy');
    $seen = app(DatabaseScope::class)->runAsClient(ClientId::fromString($other->id), fn () => [
        DB::table('generated_images')->count(), DB::table('client_assets')->count(),
    ]);
    expect($seen)->toBe([0, 0]);
});

it('requires the image:generate scope', function (): void {
    $jwt = app(IssueCapabilityToken::class)->handle(ClientId::fromString($this->client->id), 'designer', [CapabilityScope::ArtifactWrite], $this->step->run_id, $this->step->id, '1');
    imgAuthorize($this, [], $jwt)->assertStatus(403);
    rvCall('POST', '/internal/v1/images/record', $jwt, imgRecordBody($this))->assertStatus(403);
});
