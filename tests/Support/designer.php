<?php

declare(strict_types=1);

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Creative\Infrastructure\TemplateVersion;
use App\Modules\Knowledge\Infrastructure\BrandKit;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Shared helpers for the p3.designer and p3.qa tests: templates, assets, brand kits, design specs, a fake render
 * service, and a W6 run driven to its approval gate. Required once by each of those test files.
 */

const DS_COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

function dsTemplate(string $key = 'feed_post_v1', string $status = 'pass', string $commit = DS_COMMIT): Template
{
    return asOwner(function () use ($key, $status, $commit): Template {
        $t = Template::query()->create([
            'client_id' => null, 'key' => $key, 'name' => 'Feed post', 'kind' => 'feed_post',
            'schema' => ['type' => 'object', 'properties' => ['headline' => [], 'body' => [], 'cta' => [], 'brand' => [], 'layout' => [], 'colors' => []]],
            'meta' => ['sizes' => [['w' => 1080, 'h' => 1080], ['w' => 1080, 'h' => 1350], ['w' => 1080, 'h' => 1920]], 'scale' => 2, 'locales' => ['ckb', 'ar', 'en']],
        ]);
        TemplateVersion::query()->create(['template_id' => $t->id, 'client_id' => null, 'version' => 1, 'commit_sha' => $commit, 'source' => 'seed', 'fixture_status' => $status, 'fixtures_passed' => $status === 'pass' ? 9 : 0, 'fixtures_total' => 9, 'created_at' => now()]);

        return $t;
    });
}

function dsPng(int $w, int $h): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
    ob_start();
    imagepng($im);

    return (string) ob_get_clean();
}

function dsAsset(object $t, string $kind = 'image', string $status = 'approved', ?string $clientId = null, string $mime = 'image/png', bool $licensed = true): string
{
    $id = (string) Str::uuid7();
    $png = dsPng(40, 30);
    $clientId ??= $t->client->id;
    $key = "orbit/{$clientId}/{$kind}/{$id}.png";
    Storage::disk('local')->put($key, $png);
    asOwner(fn () => ClientAsset::query()->create(['id' => $id, 'client_id' => $clientId, 'storage_key' => $key, 'sha256' => hash('sha256', $png), 'original_sha256' => hash('sha256', $png), 'mime' => $mime, 'width' => 40, 'height' => 30,
        'byte_length' => strlen($png), 'provenance_note' => 'fixture', 'status' => $status, 'kind' => $kind, 'created_by' => $kind === 'generated_image' ? null : $t->owner->id, 'created_at' => now(),
        ...($licensed ? ['license_type' => 'client_supplied', 'license_holder' => 'Rojhalat Kitchen', 'license_basis' => 'Supplied by the client under the onboarding agreement.'] : []),
        ...($status === 'approved' ? ['approved_by' => $t->owner->id, 'approved_at' => now()] : [])]));

    return $id;
}

/** @param list<string> $logos */
function dsBrandKit(object $t, array $logos = [], array $colors = ['primary' => '#0b6e4f']): BrandKit
{
    return asOwner(fn () => BrandKit::query()->create([
        'id' => (string) Str::uuid7(), 'client_id' => $t->client->id, 'lineage_id' => (string) Str::uuid7(), 'version' => 1, 'created_by' => $t->owner->id, 'created_at' => now(),
        'approved_by' => $t->owner->id, 'approved_at' => now(), 'status' => 'approved',
        'colors' => $colors, 'typography' => [], 'restrictions' => [], 'disclaimers' => [], 'languages' => ['ckb', 'en'], 'logo_asset_ids' => $logos, 'tone' => 'warm',
    ]));
}

/** @return array<string, mixed> */
function dsSpec(array $over = []): array
{
    $text = fn (string $l): array => ['headline' => "Headline {$l}", 'body' => "Body text {$l} 10 AM to 11 PM", 'cta' => "Order {$l}", 'brand' => 'Rojhalat Kitchen'];

    return array_replace([
        'brief' => 'Feed post for the lunch offer', 'template_key' => 'feed_post_v1', 'template_version' => null, 'locales' => ['ckb', 'en'],
        'sizes' => [['w' => 1080, 'h' => 1080], ['w' => 1080, 'h' => 1350]], 'slots' => ['ckb' => $text('ckb'), 'en' => $text('en')],
        'colors' => ['primary' => '#0b6e4f'], 'layout' => null, 'assets' => ['logo' => null, 'product' => null],
        'imagery' => ['candidate_asset_ids' => [], 'chosen_asset_id' => null, 'notes' => null], 'copy_ref' => null,
    ], $over);
}

function dsStart(string $definition, Client $client, string $key): WorkflowRun
{
    $run = app(StartWorkflowRun::class)->handle($definition, $client, ['kind' => 'director', 'note' => 'Design it.', 'window' => null], $key, 'system');
    rvTick();

    return $run;
}

function dsWrite(string $jwt, string $kind, array $content, string $key, ?string $parent = null): TestResponse
{
    return rvCall('POST', '/internal/v1/artifacts', $jwt, ['kind' => $kind, 'title' => 'Fixture', 'content' => $content] + ($parent === null ? [] : ['parent_id' => $parent]), $key);
}

/** Completes the step (output arbitrary but valid) and starts what follows. */
function dsComplete(object $t, WorkflowRun $run, string $key, array $output, int $status = 200): RunStep
{
    $step = rvStep($run, $key);
    rvComplete($t, $step, rvEnvelope($output))->assertStatus($status);
    rvTick();

    return $step;
}

function dsResetHttp(): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
}

/**
 * The render service's answer for the request it was sent: a PNG per size (the right size, or half of it with the
 * `half_size` defect), text echoed back as accessibility text, element positions inside the safe zone, a logo box on the
 * start side when a logo is bound, and `/qa/pixels` measurements. `$defects` makes one thing wrong, so the matching
 * QA check has something to catch: logo_side, logo_pixels, copy, pixel_color, safe_zone, half_size; `pixels_down` makes
 * the pixel measurement unreachable.
 *
 * @param  array<string, bool>  $defects
 */
function dsFakeRender(array $defects = []): void
{
    $answer = function ($request) use ($defects) {
        $body = $request->data();
        $outputs = [];
        $rtl = ($body['dir'] ?? 'ltr') === 'rtl';
        $slots = array_values(array_filter(array_keys($body['params']), fn (string $k): bool => ! in_array($k, ['colors', 'layout'], true)));
        foreach ($body['sizes'] as $s) {
            $div = isset($defects['half_size']) ? 2 : 1;
            $w = intdiv($s['w'] * $s['scale'], $div);
            $h = intdiv($s['h'] * $s['scale'], $div);
            $layout = [];
            foreach ($slots as $i => $param) {
                $y = isset($defects['safe_zone']) && $i === 0 ? 40 : (int) round($s['h'] * 0.28) + $i * 90;
                $layout[] = ['param' => $param, 'x' => 96, 'y' => $y, 'width' => $s['w'] - 192, 'height' => 80, 'visible' => true, 'in_viewport' => true, 'overflows' => false, 'generated_content' => false, 'covered' => false];
            }
            $assets = [];
            foreach ($body['assets'] ?? [] as $a) {
                if ($a['key'] === 'logo') {
                    $atStart = ! isset($defects['logo_side']);
                    $left = ($rtl !== $atStart);
                    $assets[] = ['key' => 'logo', 'sha256' => $a['sha256'], 'x' => $left ? 96 : $s['w'] - 96 - 220, 'y' => 96, 'width' => 220, 'height' => 120];
                } else {
                    $assets[] = ['key' => $a['key'], 'sha256' => $a['sha256'], 'x' => 96, 'y' => 600, 'width' => 400, 'height' => 300];
                }
            }
            $outputs[] = ['size' => "{$s['w']}x{$s['h']}@{$s['scale']}", 'width_px' => $w, 'height_px' => $h, 'png_base64' => base64_encode(dsPng($w, $h)), 'layout' => $layout, 'assets' => $assets];
        }

        return Http::response(['ok' => true, 'error' => null, 'data' => [
            'outputs' => $outputs, 'a11y_text' => array_map(fn (string $k): array => ['param' => $k, 'text' => isset($defects['copy']) && $k === 'headline' ? $body['params'][$k]['text'].'!' : $body['params'][$k]['text']], $slots),
            'fonts_used' => [], 'layout' => [], 'warnings' => [],
        ]]);
    };
    $pixels = function ($request) use ($defects) {
        if (isset($defects['pixels_down'])) {
            throw new ConnectionException('connection refused');
        }
        $b = $request->data();
        $info = getimagesizefromstring((string) base64_decode($b['image_base64']));
        $tiny = base64_encode(dsPng(4, 4));
        $logo = isset($b['logo']) ? [
            'correlation' => isset($defects['logo_pixels']) ? 0.12 : 0.97, 'mad' => isset($defects['logo_pixels']) ? 0.31 : 0.02, 'background_hex' => '#121417', 'box_inside_image' => true,
            'passed' => ! isset($defects['logo_pixels']), 'reason' => isset($defects['logo_pixels']) ? 'logo_not_found_in_region' : null, 'crop_png_base64' => $tiny, 'expected_png_base64' => $tiny,
        ] : null;
        $colors = array_map(fn (array $c): array => ['key' => $c['key'], 'hex' => strtolower($c['hex']), 'coverage' => isset($defects['pixel_color']) ? 0.0 : 0.2, 'nearest_hex' => isset($defects['pixel_color']) ? '#d62828' : strtolower($c['hex']),
            'nearest_delta_e' => isset($defects['pixel_color']) ? 41.2 : 0.0, 'passed' => ! isset($defects['pixel_color'])], $b['colors'] ?? []);

        return Http::response(['ok' => true, 'error' => null, 'data' => ['dimensions' => ['width' => $info[0], 'height' => $info[1], 'matches' => $info[0] === $b['expected']['width'] && $info[1] === $b['expected']['height']], 'logo' => $logo, 'colors' => $colors]]);
    };
    Http::fake(['*/render' => $answer, '*/preview' => $answer, '*/qa/pixels' => $pixels]);
}

/**
 * An approved script/copy artifact of the client (a row set up the way an approval would leave it), whose variants hold
 * the given strings per locale.
 *
 * @param  array<string, list<string>>  $byLocale
 */
function dsApprovedCopy(object $t, array $byLocale, string $key = 'copy-run'): string
{
    // Its own run, so the graphic run's approvals and artifacts stay exactly the graphic's.
    $run = rvRun($t->client, $key);
    $step = asOwner(fn () => RunStep::query()->where('run_id', $run->id)->orderBy('created_at')->firstOrFail());
    $content = ['script_ref' => (string) Str::uuid7(), 'variants' => array_map(fn (string $l): array => ['locale' => $l, 'on_screen_text' => $byLocale[$l], 'caption' => 'Caption', 'call_to_action' => 'CTA'], array_keys($byLocale))];

    return asOwner(function () use ($t, $run, $step, $content): string {
        $approval = Approval::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $t->client->id, 'run_id' => $run->id, 'step_id' => $step->id, 'step_key' => $step->key, 'subject_type' => 'step_output', 'subject_id' => $step->id,
            'kind' => 'copy', 'round' => 0, 'status' => 'approved', 'decided_by' => $t->owner->id, 'decided_at' => now()]);
        $id = (string) Str::uuid7();
        DB::table('artifacts')->insert(['id' => $id, 'client_id' => $t->client->id, 'run_id' => $run->id, 'step_id' => $step->id, 'role_key' => 'localizer', 'kind' => 'copy', 'title' => 'Approved copy', 'status' => 'approved',
            'content' => json_encode($content), 'content_hash' => hash('sha256', json_encode($content)), 'version' => 1, 'lineage_id' => (string) Str::uuid7(), 'approval_id' => $approval->id, 'decided_at' => now(),
            'idempotency_key' => substr(hash('sha256', $id), 0, 64), 'request_hash' => hash('sha256', $id), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    });
}

/** @return array<string, mixed>|null the body of the n-th render service request to the path */
function dsRenderRequests(string $path): array
{
    return Http::recorded()->filter(fn (array $pair): bool => str_ends_with($pair[0]->url(), $path))->map(fn (array $pair): array => $pair[0]->data())->values()->all();
}

/**
 * Drives W6 through the compose step with a clean fixture (approved brand kit, approved copy, a composition that passes
 * every QA check) unless `$defects` makes the render wrong or `$spec` overrides the design spec. The review step is
 * running when it returns. Returns [run, design spec artifact id].
 *
 * @param  array<string, mixed>  $spec
 * @param  array<string, bool>  $defects
 * @return array{0: WorkflowRun, 1: string}
 */
function dsComposed(object $t, string $key = 'ds-w6', array $spec = [], array $defects = []): array
{
    $run = dsStart('graphic', $t->client, $key);
    if (! asOwner(fn () => BrandKit::query()->where('client_id', $t->client->id)->exists())) {
        dsBrandKit($t);
    }
    $base = dsSpec();
    $copyId = dsApprovedCopy($t, array_map(fn (string $l): array => array_values($base['slots'][$l]), ['ckb' => 'ckb', 'en' => 'en']), "{$key}-copy");
    $jwt = rvJwt($t, rvStep($run, 'design_spec'));
    $specId = dsWrite($jwt, 'design_spec', dsSpec($spec + ['copy_ref' => $copyId]), "{$key}-spec")->assertCreated()->json('data.artifact.id');
    dsComplete($t, $run, 'design_spec', ['design_spec_artifact_id' => $specId, 'template_key' => 'feed_post_v1', 'locales' => ['ckb', 'en'], 'sizes' => ['1080x1080', '1080x1350'], 'preview_warnings' => [], 'natives_to_check' => ['ckb']]);
    dsComplete($t, $run, 'imagery', ['design_spec_artifact_id' => $specId, 'image_status' => 'not_requested', 'candidates' => [], 'chosen_asset_id' => null, 'usd_estimate_total' => '0']);
    dsFakeRender($defects);
    rvCall('POST', '/internal/v1/render/compose', rvJwt($t, rvStep($run, 'compose')), ['artifact_id' => $specId], "{$key}-compose")->assertOk();
    dsComplete($t, $run, 'compose', ['design_spec_artifact_id' => $specId, 'jobs' => [], 'warnings' => [], 'unresolved_defects' => []]);

    return [$run, $specId];
}

/**
 * Drives W6 to its gate (see dsComposed). Returns [run, approval|null, graphic artifact id, spec artifact id]; the
 * approval is null when the gate sent the work back.
 *
 * @param  array<string, mixed>  $spec
 * @param  array<string, bool>  $defects
 */
function dsGraphicToGate(object $t, string $key = 'ds-w6', array $spec = [], array $defects = [], int $finalStatus = 200): array
{
    [$run, $specId] = dsComposed($t, $key, $spec, $defects);
    dsComplete($t, $run, 'review', ['artifact_id' => $specId, 'verdict' => 'pass', 'findings' => [], 'checks_run' => ['brand'], 'needs_native_review' => true]);
    $fin = rvJwt($t, rvStep($run, 'finalize'));
    $graphic = dsWrite($fin, 'graphic', ['design_spec_artifact_ids' => [$specId], 'caption' => 'Lunch is served'], "{$key}-graphic")->assertCreated()->json('data.artifact.id');
    rvCall('POST', "/internal/v1/artifacts/{$graphic}/submit", $fin, [])->assertOk();
    dsComplete($t, $run, 'finalize', ['graphic_artifact_id' => $graphic, 'design_spec_artifact_ids' => [$specId], 'locales' => ['ckb', 'en'], 'applied_findings' => 0, 'set_aside' => [], 'native_review_needed' => ['ckb']], $finalStatus);

    return [$run, asOwner(fn () => Approval::query()->where('run_id', $run->id)->where('status', 'pending')->first()), $graphic, $specId];
}

function dsDecide(object $t, Approval $approval, string $decision, string $key): TestResponse
{
    return test()->actingAs($t->owner)->postJson('/api/v1/approvals', [
        'approval_id' => $approval->id, 'decision' => $decision, 'note' => $decision === 'approve' ? null : 'Fixture note.', 'reason_code' => $decision === 'approve' ? null : 'wrong_angle',
    ], ['Idempotency-Key' => $key]);
}
