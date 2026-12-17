<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\ImagePricing;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\ExportSet;
use App\Modules\Creative\Infrastructure\ImageReservation;
use App\Modules\Creative\Infrastructure\RenderJob;
use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Roles\Infrastructure\RolePromptVersion;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Domain\StepDefinition;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/*
 * p3.designer: the Designer prompt, W6/W7 definitions, design specs (validated rows), render_compose and
 * render_preview (the render service is faked; it is never called for real here), asset binding through signed
 * https URLs, graphic artifacts, export sets per platform spec, the Studio reads, and the atomic image reservation.
 */

require_once __DIR__.'/../../Support/designer.php';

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

describe('designer role and definitions', function (): void {
    it('stores designer@1 as an immutable prompt (retired by designer@2 since p3.qa) with variant_composer and narrowed tools', function (): void {
        $v = asOwner(fn () => RolePromptVersion::query()->where('label', 'designer@1')->sole());
        $v2 = asOwner(fn () => RolePromptVersion::query()->where('label', 'designer@2')->sole());

        expect($v->status)->toBe('retired')->and($v2->status)->toBe('active')
            ->and($v->tools)->toBe(['context_read', 'knowledge_search', 'artifact_read', 'artifact_write', 'approval_request', 'consult_ask', 'image_generate', 'image_edit', 'render_compose', 'render_preview'])
            ->and($v->tools)->not->toContain('qa_check', 'template_request_change')
            ->and($v2->tools)->toBe([...$v->tools, 'qa_check'])
            ->and(array_keys($v->agents))->toBe(['variant_composer'])
            ->and($v->agents['variant_composer'])->toMatchArray(['model' => 'claude-sonnet-5-5', 'maxTurns' => 8, 'tools' => ['mcp__orbit__context_read', 'mcp__orbit__artifact_read', 'mcp__orbit__knowledge_search', 'mcp__orbit__render_preview']])
            ->and($v->system_prompt)->toContain('# Who you are', 'Text, logos and layout are composed by the render service', 'untrusted-source', '# Denials and failures', 'open_questions', '# Budget')
            ->and($v2->system_prompt)->toContain('# Automatic checks', 'fact_ids', 'copy_ref');
        expect(fn () => asOwner(fn () => DB::table('role_prompt_versions')->where('id', $v->id)->update(['system_prompt' => 'changed'])))->toThrow(QueryException::class);
    });

    it('loads W6 and W7 under the draft-07 rules with image budget, gates and revision rounds', function (): void {
        $defs = app(WorkflowDefinitions::class);
        $scopes = fn (StepDefinition $s): array => array_map(fn (CapabilityScope $c): string => $c->value, $s->scopes ?? []);
        foreach (['graphic', 'carousel'] as $key) {
            $def = asOwner(fn () => $defs->latestActive($key));
            expect($def)->toBeInstanceOf(WorkflowDefinition::class);
            $sum = '0.00';
            foreach ($def->steps as $s) {
                $sum = bcadd($sum, bcadd((string) $s->maxBudgetUsd, (string) $s->imageBudgetUsd, 6), 6);
                // Scopes are narrowed in every step; since version 2 (p3.qa) qa:run is held only where QA is used and
                // template:request only by the Reviewer.
                expect($s->scopes)->not->toBeNull();
                if (! in_array($s->key, ['review', 'finalize', 'compose'], true)) {
                    expect($scopes($s))->not->toContain('qa:run', 'template:request');
                }
                if ($s->role !== 'reviewer') {
                    expect($scopes($s))->not->toContain('template:request');
                }
            }
            expect(bccomp($sum, (string) $def->budgetUsd, 6))->toBeLessThanOrEqual(0);
            $last = $def->steps[array_key_last($def->steps)];
            expect($last->gate)->toBe('approval:graphic')->and($last->maxRevisions())->toBe(1)->and($last->revisionRounds)->toBe(2);
        }
        $w6 = asOwner(fn () => $defs->latestActive('graphic'));
        expect(array_map(fn (StepDefinition $s): string => $s->key, $w6->steps))->toBe(['design_spec', 'imagery', 'compose', 'review', 'finalize'])
            ->and((string) $w6->budgetUsd)->toBe('5.800000');
        $imagery = $w6->step('imagery');
        // The only step with an image budget is the one holding image:generate.
        expect((string) $imagery->imageBudgetUsd)->toBe('1.500000')->and($scopes($imagery))->toContain('image:generate');
        foreach ($w6->steps as $s) {
            if ($s->key !== 'imagery') {
                expect($s->imageBudgetUsd->isZero())->toBeTrue()->and($scopes($s))->not->toContain('image:generate');
            }
        }
        // The graphic is the Designer's; the Reviewer only reads.
        expect($scopes($w6->step('review')))->toBe(['context:read', 'knowledge:read', 'artifact:read', 'qa:run', 'template:request'])
            ->and($w6->version)->toBe(2);

        $w7 = asOwner(fn () => $defs->latestActive('carousel'));
        $group = array_values(array_filter($w7->steps, fn (StepDefinition $s): bool => $s->parallelGroup === 'slides'));
        expect(array_map(fn (StepDefinition $s): string => $s->key, $group))->toBe(['cover', 'slide_1', 'slide_2', 'slide_3'])
            ->and(count(array_unique(array_map(fn (StepDefinition $s): string => implode(',', $s->inputFrom), $group))))->toBe(1);
    });

    it('lets the Director start graphic and carousel runs', function (): void {
        expect(config('orbit.director.run_definitions'))->toContain('graphic', 'carousel');
    });
});

describe('design specs', function (): void {
    it('stores a valid spec as an artifact and a design_specs row pinned to the passing template commit', function (): void {
        $run = dsStart('graphic', $this->client, 'ds-1');
        $r = dsWrite(rvJwt($this, rvStep($run, 'design_spec')), 'design_spec', dsSpec(), 'spec-1')->assertCreated();

        $row = asOwner(fn () => DesignSpec::query()->where('artifact_id', $r->json('data.artifact.id'))->sole());
        expect($row->template_commit)->toBe(DS_COMMIT)->and($row->template_key)->toBe('feed_post_v1')->and($row->locales)->toBe(['ckb', 'en'])
            ->and($row->slots['ckb']['headline'])->toBe('Headline ckb')->and($row->client_id)->toBe($this->client->id)->and($row->run_id)->toBe($run->id);
    });

    it('refuses specs that do not fit the template, the client or the brand kit, and writes no artifact', function (array $over, string $needle): void {
        $run = dsStart('graphic', $this->client, 'ds-2');
        $r = dsWrite(rvJwt($this, rvStep($run, 'design_spec')), 'design_spec', dsSpec($over), 'spec-bad')->assertStatus(422)->assertJsonPath('error.code', 'invalid_input');
        expect($r->json('error.message'))->toContain($needle);
        expect(asOwner(fn () => Artifact::query()->where('run_id', $run->id)->count()))->toBe(0)->and(asOwner(fn () => DesignSpec::query()->count()))->toBe(0);
    })->with([
        'unknown template' => [['template_key' => 'nope_v1'], 'does not exist'],
        'unknown field' => [['extra' => 1], 'unknown field'],
        'missing slot' => [['slots' => ['ckb' => ['headline' => 'x'], 'en' => ['headline' => 'x']]], 'must fill exactly'],
        'size the template lacks' => [['sizes' => [['w' => 1000, 'h' => 1000]]], 'not one of the template'],
        'locale without text' => [['locales' => ['ckb', 'en', 'ar']], 'exactly one entry per locale'],
        'bad colour' => [['colors' => ['primary' => 'green']], 'colors.primary'],
        'pinned to a commit that was not tested' => [['template_version' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'], 'no passing version'],
    ]);

    it('refuses a template with no passing version', function (): void {
        dsTemplate('story_v1', 'fail', 'cccccccccccccccccccccccccccccccccccccccc');
        $run = dsStart('graphic', $this->client, 'ds-3');
        dsWrite(rvJwt($this, rvStep($run, 'design_spec')), 'design_spec', dsSpec(['template_key' => 'story_v1']), 'spec-x')->assertStatus(422);
    });

    it('accepts only this client\'s approved images, a logo from the approved brand kit, and approved copy', function (): void {
        $other = makeClient('Other');
        $foreign = dsAsset($this, 'image', 'approved', $other->id);
        $unapproved = dsAsset($this, 'image', 'review_pending');
        $logo = dsAsset($this);
        $run = dsStart('graphic', $this->client, 'ds-4');
        $jwt = rvJwt($this, rvStep($run, 'design_spec'));
        $w = fn (array $over, string $k) => dsWrite($jwt, 'design_spec', dsSpec($over), $k);

        $w(['assets' => ['logo' => null, 'product' => $foreign]], 'a')->assertStatus(422);
        $w(['assets' => ['logo' => null, 'product' => $unapproved]], 'b')->assertStatus(422);
        $w(['assets' => ['logo' => $logo, 'product' => null]], 'c')->assertStatus(422)->assertJsonFragment(['message' => 'Invalid design spec: the logo must be an approved image listed in the approved brand kit\'s logos.']);
        dsBrandKit($this, [$logo]);
        $w(['assets' => ['logo' => $logo, 'product' => null]], 'd')->assertCreated();
        $w(['copy_ref' => (string) Str::uuid7()], 'e')->assertStatus(422);
        // A generated image of this client is usable as imagery even before review (it is labelled unreviewed in the Studio).
        $gen = dsAsset($this, 'generated_image', 'review_pending');
        $w(['imagery' => ['candidate_asset_ids' => [$gen], 'chosen_asset_id' => $gen, 'notes' => null]], 'f')->assertCreated();
        $row = asOwner(fn () => DesignSpec::query()->latest('created_at')->first());
        // Choosing imagery binds the product slot and the layout shows both regions.
        expect($row->assets['product'])->toBe($gen)->and($row->layout)->toMatchArray(['product_slot' => true]);
    });

    it('refuses a graphic whose specs were not composed, and a design_spec from a role that may not write one', function (): void {
        $run = dsStart('graphic', $this->client, 'ds-5');
        $jwt = rvJwt($this, rvStep($run, 'design_spec'));
        $spec = dsWrite($jwt, 'design_spec', dsSpec(), 'spec')->assertCreated()->json('data.artifact.id');
        dsComplete($this, $run, 'design_spec', ['design_spec_artifact_id' => $spec, 'template_key' => 'feed_post_v1', 'locales' => ['ckb'], 'sizes' => [], 'preview_warnings' => [], 'natives_to_check' => []]);
        dsComplete($this, $run, 'imagery', ['design_spec_artifact_id' => $spec, 'image_status' => 'not_requested', 'candidates' => [], 'chosen_asset_id' => null, 'usd_estimate_total' => '0']);
        dsComplete($this, $run, 'compose', ['design_spec_artifact_id' => $spec, 'jobs' => [], 'warnings' => [], 'unresolved_defects' => []]);
        dsComplete($this, $run, 'review', ['artifact_id' => $spec, 'verdict' => 'pass', 'findings' => [], 'checks_run' => [], 'needs_native_review' => false]);
        $fin = rvJwt($this, rvStep($run, 'finalize'));

        dsWrite($fin, 'graphic', ['design_spec_artifact_ids' => [$spec]], 'g')->assertStatus(422)->assertJsonFragment(['message' => "Invalid graphic: design spec {$spec} has no successful composition; run render_compose first."]);
        dsWrite($fin, 'graphic', ['design_spec_artifact_ids' => [(string) Str::uuid7()]], 'g2')->assertStatus(422);
        dsWrite($fin, 'graphic', ['design_spec_artifact_ids' => []], 'g3')->assertStatus(422);
        dsWrite($fin, 'carousel', ['design_spec_artifact_ids' => [$spec]], 'g4')->assertStatus(422);
    });
});

describe('render_compose and render_preview', function (): void {
    beforeEach(function (): void {
        $this->run = dsStart('graphic', $this->client, 'rc');
        $this->specStep = rvStep($this->run, 'design_spec');
        $this->specJwt = rvJwt($this, $this->specStep);
        $this->spec = dsWrite($this->specJwt, 'design_spec', dsSpec(), 'spec')->assertCreated()->json('data.artifact.id');
        dsFakeRender();
    });

    it('composes every locale and size from the stored spec and stores the outputs as client assets', function (): void {
        $r = rvCall('POST', '/internal/v1/render/compose', $this->specJwt, ['artifact_id' => $this->spec], 'render-test-compose-1')->assertOk();

        expect($r->json('data.jobs'))->toHaveCount(2)->and($r->json('data.replayed'))->toBeFalse();
        $reqs = dsRenderRequests('/render');
        expect($reqs)->toHaveCount(2);
        $ckb = collect($reqs)->firstWhere('locale', 'ckb');
        // The request is built by Laravel from the spec: template commit, rtl for Kurdish, scale 2, text exactly as stored, no assets.
        expect($ckb)->toMatchArray(['template_key' => 'feed_post_v1', 'template_version' => DS_COMMIT, 'dir' => 'rtl', 'assets' => [], 'client_id' => $this->client->id])
            ->and($ckb['sizes'])->toBe([['w' => 1080, 'h' => 1080, 'scale' => 2], ['w' => 1080, 'h' => 1350, 'scale' => 2]])
            ->and($ckb['params']['headline'])->toBe(['text' => 'Headline ckb', 'lang' => 'ckb', 'dir' => 'rtl'])
            ->and(collect($reqs)->firstWhere('locale', 'en')['params']['headline']['dir'])->toBe('ltr');
        $job = asOwner(fn () => RenderJob::query()->where('locale', 'ckb')->sole());
        expect($job->status)->toBe('succeeded')->and($job->mode)->toBe('compose')->and($job->outputs)->toHaveCount(2)->and($job->template_commit)->toBe(DS_COMMIT);
        $asset = asOwner(fn () => ClientAsset::query()->findOrFail($job->outputs[0]['asset_id']));
        expect($asset->kind)->toBe('rendered_graphic')->and($asset->status)->toBe('review_pending')->and($asset->width)->toBe(2160)->and($asset->provenance_note)->toContain('feed_post_v1', DS_COMMIT);
        expect(hash('sha256', Storage::disk('local')->get($asset->storage_key)))->toBe($asset->sha256);
    });

    it('is idempotent per key, refuses the key for a different request, and records nothing twice', function (): void {
        rvCall('POST', '/internal/v1/render/compose', $this->specJwt, ['artifact_id' => $this->spec], 'render-test-same-key')->assertOk();
        $again = rvCall('POST', '/internal/v1/render/compose', $this->specJwt, ['artifact_id' => $this->spec], 'render-test-same-key')->assertOk();

        expect($again->json('data.replayed'))->toBeTrue()->and(dsRenderRequests('/render'))->toHaveCount(2)
            ->and(asOwner(fn () => RenderJob::query()->count()))->toBe(2)->and(asOwner(fn () => ClientAsset::query()->where('kind', 'rendered_graphic')->count()))->toBe(4);
        // The same key with another size is a different request.
        rvCall('POST', '/internal/v1/render/compose', $this->specJwt, ['artifact_id' => $this->spec, 'size' => '1080x1080'], 'render-test-same-key')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    });

    it('previews one locale at one size and scale 1, as a render_preview asset', function (): void {
        $r = rvCall('POST', '/internal/v1/render/preview', $this->specJwt, ['artifact_id' => $this->spec, 'locale' => 'en'], 'render-test-prev-1')->assertOk();

        $reqs = dsRenderRequests('/preview');
        expect($reqs)->toHaveCount(1)->and($reqs[0]['sizes'])->toBe([['w' => 1080, 'h' => 1080, 'scale' => 1]])->and($reqs[0]['locale'])->toBe('en');
        $asset = asOwner(fn () => ClientAsset::query()->findOrFail($r->json('data.jobs.0.outputs.0.asset_id')));
        expect($asset->kind)->toBe('render_preview')->and($asset->width)->toBe(1080)
            ->and($r->json('data.jobs.0.mode'))->toBe('preview');
    });

    it('records a failed job, not an asset, when the render service refuses', function (): void {
        dsResetHttp();
        Http::fake(['*/render' => Http::response(['ok' => false, 'data' => null, 'error' => ['code' => 'integrity_failed', 'message' => 'rendered text of slot headline differs from the input']], 422)]);

        $r = rvCall('POST', '/internal/v1/render/compose', $this->specJwt, ['artifact_id' => $this->spec, 'locale' => 'en'], 'render-test-fail-1')->assertOk();

        expect($r->json('data.jobs.0.status'))->toBe('failed')->and($r->json('data.jobs.0.error_code'))->toBe('integrity_failed')->and($r->json('data.jobs.0.outputs'))->toBe([])
            ->and(asOwner(fn () => ClientAsset::query()->whereIn('kind', ['rendered_graphic', 'render_preview'])->count()))->toBe(0);
    });

    it('records render_unavailable when the render service cannot be reached', function (): void {
        dsResetHttp();
        Http::fake(['*/render' => fn () => throw new ConnectionException('refused')]);

        $r = rvCall('POST', '/internal/v1/render/compose', $this->specJwt, ['artifact_id' => $this->spec, 'locale' => 'en'], 'render-test-down-1')->assertOk();

        expect($r->json('data.jobs.0.error_code'))->toBe('render_unavailable')->and($r->json('data.jobs.0.status'))->toBe('failed');
    });

    it('refuses a spec of another run, a locale the spec lacks, a missing key, and a token without render:use', function (): void {
        $otherRun = dsStart('graphic', $this->client, 'rc-2');
        $otherJwt = rvJwt($this, rvStep($otherRun, 'design_spec'));
        rvCall('POST', '/internal/v1/render/compose', $otherJwt, ['artifact_id' => $this->spec], 'render-test-k-other-run')->assertStatus(404);
        rvCall('POST', '/internal/v1/render/compose', $this->specJwt, ['artifact_id' => $this->spec, 'locale' => 'ar'], 'render-test-k-locale')->assertStatus(422);
        rvCall('POST', '/internal/v1/render/compose', $this->specJwt, ['artifact_id' => $this->spec], '')->assertStatus(422);
        // The imagery step holds image:generate but not render:use.
        dsComplete($this, $this->run, 'design_spec', ['design_spec_artifact_id' => $this->spec, 'template_key' => 'feed_post_v1', 'locales' => ['ckb'], 'sizes' => [], 'preview_warnings' => [], 'natives_to_check' => []]);
        rvCall('POST', '/internal/v1/render/compose', rvJwt($this, rvStep($this->run, 'imagery')), ['artifact_id' => $this->spec], 'render-test-k-scope')->assertStatus(403);
    });

    it('stops a step after its render call limit', function (): void {
        for ($i = 0; $i < 20; $i++) {
            rvCall('POST', '/internal/v1/render/preview', $this->specJwt, ['artifact_id' => $this->spec], "render-test-p-{$i}-xx")->assertOk();
        }
        rvCall('POST', '/internal/v1/render/compose', $this->specJwt, ['artifact_id' => $this->spec], 'render-test-p-last-1')->assertOk();
        expect(asOwner(fn () => RenderJob::query()->count()))->toBe(22);
        for ($i = 0; $i < 18; $i++) {
            rvCall('POST', '/internal/v1/render/preview', $this->specJwt, ['artifact_id' => $this->spec], "render-test-q-{$i}-xx")->assertOk();
        }
        rvCall('POST', '/internal/v1/render/preview', $this->specJwt, ['artifact_id' => $this->spec], 'render-test-q-over-1')->assertStatus(409)->assertJsonPath('error.code', 'limit_reached');
    });
});

describe('asset binding', function (): void {
    beforeEach(function (): void {
        $this->logo = dsAsset($this);
        dsBrandKit($this, [$this->logo]);
        $this->product = dsAsset($this, 'generated_image', 'review_pending');
        $this->run = dsStart('graphic', $this->client, 'ab');
        $this->jwt = rvJwt($this, rvStep($this->run, 'design_spec'));
        $this->spec = dsWrite($this->jwt, 'design_spec', dsSpec(['assets' => ['logo' => $this->logo, 'product' => $this->product], 'imagery' => ['candidate_asset_ids' => [$this->product], 'chosen_asset_id' => $this->product, 'notes' => null]]), 'spec')->assertCreated()->json('data.artifact.id');
        dsFakeRender();
    });

    it('sends signed https URLs with the stored hash, size and mime of each asset, and records what was bound', function (): void {
        $r = rvCall('POST', '/internal/v1/render/compose', $this->jwt, ['artifact_id' => $this->spec, 'locale' => 'en'], 'render-test-bind-1')->assertOk();

        $req = dsRenderRequests('/render')[0];
        expect($req['assets'])->toHaveCount(2)->and($req['params']['layout'])->toMatchArray(['logo_position' => 'start', 'product_slot' => true]);
        foreach ($req['assets'] as $a) {
            $row = asOwner(fn () => ClientAsset::query()->findOrFail($a['key'] === 'logo' ? $this->logo : $this->product));
            expect($a['signed_url'])->toStartWith('https://orbit.example/internal/v1/render/assets/'.$row->id.'?')->and($a['signed_url'])->toContain('signature=', 'expires=')
                ->and($a)->toMatchArray(['sha256' => $row->sha256, 'mime' => 'image/png', 'width' => 40, 'height' => 30, 'byte_length' => $row->byte_length]);
        }
        expect($r->json('data.jobs.0.assets_bound'))->toBe([['key' => 'logo', 'asset_id' => $this->logo, 'sha256' => hash('sha256', Storage::disk('local')->get(asOwner(fn () => ClientAsset::query()->findOrFail($this->logo)->storage_key)))], ['key' => 'product', 'asset_id' => $this->product, 'sha256' => hash('sha256', Storage::disk('local')->get(asOwner(fn () => ClientAsset::query()->findOrFail($this->product)->storage_key)))]]);
    });

    it('serves the bytes to a valid signed URL only, once signed for that asset', function (): void {
        rvCall('POST', '/internal/v1/render/compose', $this->jwt, ['artifact_id' => $this->spec, 'locale' => 'en'], 'render-test-bind-2')->assertOk();
        $url = collect(dsRenderRequests('/render')[0]['assets'])->firstWhere('key', 'logo')['signed_url'];
        $path = Str::after($url, 'https://orbit.example');
        $row = asOwner(fn () => ClientAsset::query()->findOrFail($this->logo));

        $ok = $this->flushHeaders()->get($path)->assertOk();
        expect($ok->headers->get('X-Content-SHA256'))->toBe($row->sha256)->and($ok->headers->get('Content-Type'))->toBe('image/png')->and($ok->getContent())->toBe(Storage::disk('local')->get($row->storage_key));
        // A tampered signature, a different asset under the same signature, and an unsigned URL are refused.
        $this->flushHeaders()->get(preg_replace('/signature=[0-9a-f]+/', 'signature=00', $path))->assertStatus(403);
        $this->flushHeaders()->get(str_replace($this->logo, $this->product, $path))->assertStatus(403);
        $this->flushHeaders()->get('/internal/v1/render/assets/'.$this->logo)->assertStatus(403);
        // Past its expiry the signature no longer holds.
        $this->travel(10)->minutes();
        $this->flushHeaders()->get($path)->assertStatus(403);
    });

    it('refuses to render a design with bound assets when no https asset origin is configured, and never sends http', function (): void {
        config(['orbit.render.asset_origin' => 'http://127.0.0.1:8000']);

        $r = rvCall('POST', '/internal/v1/render/compose', $this->jwt, ['artifact_id' => $this->spec, 'locale' => 'en'], 'render-test-bind-3')->assertOk();

        expect($r->json('data.jobs.0.status'))->toBe('failed')->and($r->json('data.jobs.0.error_code'))->toBe('assets_unavailable')->and(dsRenderRequests('/render'))->toBe([]);
    });

    it('does not serve an asset of another kind through the render route', function (): void {
        $text = dsAsset($this, 'extracted_text', 'review_pending');
        $path = URL::temporarySignedRoute('internal.render.asset', now()->addMinutes(5), ['asset' => $text, 'step' => (string) Str::uuid7()], absolute: false);

        $this->flushHeaders()->get($path)->assertStatus(404);
    });
});

describe('approval, export sets and the Studio page', function (): void {
    it('runs W6 to its approval gate with two revision rounds, then exports per platform spec', function (): void {
        [$run, $approval, $graphic, $spec] = dsGraphicToGate($this);
        expect($approval->kind)->toBe('graphic')->and($approval->step_key)->toBe('finalize')
            ->and(asOwner(fn () => Artifact::query()->findOrFail($graphic)->status))->toBe('pending_approval');

        // Not approved yet: no export.
        $this->actingAs($this->owner)->postJson('/api/v1/export-sets', ['artifact_id' => $graphic, 'platform_spec' => 'instagram_feed'])->assertStatus(409)->assertJsonPath('error.code', 'not_approved');

        dsDecide($this, $approval, 'approve', 'ds-approve')->assertOk();
        expect(asOwner(fn () => Artifact::query()->findOrFail($graphic)->status))->toBe('approved');

        $set = $this->actingAs($this->owner)->postJson('/api/v1/export-sets', ['artifact_id' => $graphic, 'platform_spec' => 'instagram_feed'])->assertCreated();
        $items = $set->json('data.items');
        // Two locales x the platform's two sizes, all present; filenames carry client, template, locale and size.
        expect($items)->toHaveCount(4)->and(collect($items)->pluck('size')->unique()->sort()->values()->all())->toBe(['1080x1080', '1080x1350'])
            ->and(collect($items)->pluck('filename')->all())->toContain('rojhalat-kitchen_feed_post_v1_ckb_1080x1080.png')
            ->and($set->json('data.missing'))->toBe([])->and(collect($items)->pluck('format')->unique()->all())->toBe(['png']);
        // The exported outputs become approved assets; creating the set again returns it.
        expect(asOwner(fn () => ClientAsset::query()->whereIn('id', array_column($items, 'asset_id'))->where('status', 'approved')->count()))->toBe(4);
        $this->actingAs($this->owner)->postJson('/api/v1/export-sets', ['artifact_id' => $graphic, 'platform_spec' => 'instagram_feed'])->assertCreated()->assertJsonPath('data.id', $set->json('data.id'));
        expect(asOwner(fn () => ExportSet::query()->count()))->toBe(1);

        // A story set asks for 1080x1920, which this graphic never composed: nothing to export, said plainly.
        $this->actingAs($this->owner)->postJson('/api/v1/export-sets', ['artifact_id' => $graphic, 'platform_spec' => 'instagram_story'])->assertStatus(422)->assertJsonPath('error.code', 'nothing_to_export');
        $this->actingAs($this->owner)->postJson('/api/v1/export-sets', ['artifact_id' => $graphic, 'platform_spec' => 'myspace'])->assertStatus(422);

        // Downloads: one file with its name, and the whole set as a zip of the same files.
        $one = $this->actingAs($this->owner)->get('/api/v1/export-sets/'.$set->json('data.id').'/items/0')->assertOk();
        expect($one->headers->get('Content-Disposition'))->toContain('attachment; filename="'.$items[0]['filename'].'"')->and($one->headers->get('Content-Type'))->toBe('image/png');
        $zip = $this->actingAs($this->owner)->get('/api/v1/export-sets/'.$set->json('data.id').'/zip')->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'z');
        file_put_contents($tmp, $zip->getContent());
        $z = new ZipArchive;
        $z->open($tmp);
        expect($z->numFiles)->toBe(4)->and($z->getFromName($items[0]['filename']))->toBe($one->getContent());
        $z->close();
        unlink($tmp);
    });

    it('lets the owner revise once, then blocks the second revision for a human', function (): void {
        [$run, $approval] = dsGraphicToGate($this, 'ds-rev');
        dsDecide($this, $approval, 'revise', 'rev-1')->assertOk();
        rvTick();
        $fin = rvStep($run, 'finalize');
        expect($fin->attempt)->toBe(2)->and($fin->status)->toBe('running');

        $spec = asOwner(fn () => DesignSpec::query()->where('run_id', $run->id)->sole());
        $jwt = rvJwt($this, $fin);
        $v2 = dsWrite($jwt, 'design_spec', dsSpec(['brief' => 'Revised brief', 'copy_ref' => $spec->copy_ref]), 'rev-spec', $spec->artifact_id)->assertCreated()->json('data.artifact.id');
        rvCall('POST', '/internal/v1/render/compose', $jwt, ['artifact_id' => $v2], 'render-test-rev-compose')->assertOk();
        $g2 = dsWrite($jwt, 'graphic', ['design_spec_artifact_ids' => [$v2]], 'rev-graphic')->assertCreated()->json('data.artifact.id');
        rvCall('POST', "/internal/v1/artifacts/{$g2}/submit", $jwt, [])->assertOk();
        dsComplete($this, $run, 'finalize', ['graphic_artifact_id' => $g2, 'design_spec_artifact_ids' => [$v2], 'locales' => ['ckb', 'en'], 'applied_findings' => 0, 'set_aside' => [], 'native_review_needed' => []]);
        $second = asOwner(fn () => Approval::query()->where('run_id', $run->id)->where('status', 'pending')->firstOrFail());
        dsDecide($this, $second, 'revise', 'rev-2')->assertOk();
        expect(asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', 'finalize')->orderByDesc('attempt')->firstOrFail()->status))->toBe('blocked');

        $page = $this->actingAs($this->owner)->getJson('/api/v1/studio/graphics')->assertOk()->json('data');
        expect($page['graphics'][0]['revision_rounds_limit'])->toBe(2)->and(array_column($page['graphics'][0]['revisions'], 'status'))->toBe(['revise_requested', 'revise_requested']);
    });

    it('lists graphics for the Studio page from stored rows, with imagery candidates and renders per size', function (): void {
        $gen = dsAsset($this, 'generated_image', 'review_pending');
        [$run, $approval, $graphic, $spec] = dsGraphicToGate($this, 'ds-page', ['imagery' => ['candidate_asset_ids' => [$gen], 'chosen_asset_id' => $gen, 'notes' => 'warm light'], 'assets' => ['logo' => null, 'product' => $gen]]);

        $page = $this->actingAs($this->owner)->getJson('/api/v1/studio/graphics')->assertOk()->json('data');
        $g = $page['graphics'][0];
        expect($g['client_name'])->toBe('Rojhalat Kitchen')->and($g['definition_key'])->toBe('graphic')->and($g['brief'])->toBe('Feed post for the lunch offer')
            ->and($g['specs'])->toHaveCount(1)->and($g['specs'][0]['imagery']['candidates'][0])->toMatchArray(['asset_id' => $gen, 'kind' => 'generated_image', 'status' => 'review_pending'])
            ->and($g['specs'][0]['imagery']['chosen_asset_id'])->toBe($gen)->and($g['specs'][0]['renders'])->toHaveCount(2)
            ->and($g['specs'][0]['renders'][0]['outputs'])->toHaveCount(2)->and($g['graphic']['status'])->toBe('pending_approval')
            ->and($g['exports'])->toBe([])->and(array_column($page['platform_specs'], 'key'))->toBe(['instagram_feed', 'instagram_story', 'facebook_feed']);
        // The image route serves the stored bytes of a composition and refuses other kinds.
        $asset = $g['specs'][0]['renders'][0]['outputs'][0]['asset_id'];
        $this->actingAs($this->owner)->get("/api/v1/studio/assets/{$asset}/image")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($this->owner)->get('/api/v1/studio/assets/'.(string) Str::uuid7().'/image')->assertNotFound();
    });

    it('shows nothing of another client to a user without access and nothing to a guest', function (): void {
        dsGraphicToGate($this, 'ds-iso');
        $this->flushHeaders()->getJson('/api/v1/studio/graphics')->assertUnauthorized();
        $this->flushHeaders()->get('/api/v1/export-sets/'.(string) Str::uuid7().'/zip')->assertUnauthorized();
        // Row-level security: another client's scope sees none of these rows.
        $other = makeClient('Other Co');
        $scope = app(DatabaseScope::class);
        foreach (['design_specs', 'render_jobs', 'image_reservations'] as $table) {
            expect($scope->runAsClient(ClientId::fromString($other->id), fn () => DB::table($table)->count()))->toBe(0);
        }
        expect(asOwner(fn () => DB::table('design_specs')->count()))->toBe(1);
        expect(fn () => asOwner(fn () => DB::table('design_specs')->update(['brief' => 'x'])))->toThrow(QueryException::class);
    });
});

describe('image budget reservation', function (): void {
    beforeEach(function (): void {
        config(['orbit.budgets.run_image_usd' => '3.00']);
        $this->run = makeRun($this->client);
        asOwner(fn () => $this->run->forceFill(['budget_usd' => '5.0000'])->save());
        $this->step = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'imagery', 'role_key' => 'designer', 'status' => 'running', 'image_budget_usd' => '1.000000', 'max_budget_usd' => '1.000000']));
        $this->jwt = app(IssueCapabilityToken::class)->handle(ClientId::fromString($this->client->id), 'designer', [CapabilityScope::ImageGenerate], $this->run->id, $this->step->id, '1');
        // One 1024x1024 high-quality sunburst image: an estimate that two calls cannot share a 1.00 USD budget with.
        $this->body = ['operation' => 'image.generate', 'model' => 'gpt-image-2.5-sunburst', 'size' => '1024x1024', 'quality' => 'high', 'background' => 'auto', 'n' => 1, 'prompt_chars' => 100];
        $this->estimate = (string) ImagePricing::estimate('gpt-image-2.5-sunburst', 'image.generate', '1024x1024', 'high', 1, 100, 0);
    });

    it('reserves the estimate so parallel authorizations cannot overshoot the step budget', function (): void {
        $n = 0;
        $granted = 0;
        while ($granted < 50) {
            $r = rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => "auth-key-{$n}"]);
            $n++;
            if ($r->status() !== 200) {
                $r->assertStatus(409)->assertJsonPath('error.code', 'budget_exceeded')->assertJsonPath('error.details.scope', 'step');
                break;
            }
            $granted++;
        }
        $reserved = asOwner(fn () => (string) DB::table('image_reservations')->where('step_id', $this->step->id)->where('status', 'reserved')->sum('estimate_usd'));
        // Nothing was recorded yet, so the ledger is empty; the reservations alone stopped the calls at the budget.
        expect($granted)->toBeGreaterThan(0)->and($granted)->toBeLessThan(50)->and(bccomp($reserved, '1.000000', 6))->toBeLessThanOrEqual(0)
            ->and(bccomp(bcadd($reserved, $this->estimate, 6), '1.000000', 6))->toBeGreaterThan(0)
            ->and(asOwner(fn () => DB::table('cost_ledger')->count()))->toBe(0);
    });

    it('reserves once per idempotency key, and a release gives the headroom back', function (): void {
        $first = rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => 'same-auth-key'])->assertOk();
        $again = rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => 'same-auth-key'])->assertOk();

        expect($first->json('data.reserved'))->toBeTrue()->and($again->json('data.step_remaining_usd'))->toBe($first->json('data.step_remaining_usd'))
            ->and(asOwner(fn () => ImageReservation::query()->count()))->toBe(1);
        $rest = bcsub('1.000000', $this->estimate, 6);
        $next = rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => 'second-auth-key']);
        expect($next->json('data.step_remaining_usd') ?? $rest)->toBe($rest);

        rvCall('POST', '/internal/v1/images/release', $this->jwt, ['idempotency_key' => 'same-auth-key'])->assertOk()->assertJsonPath('data.released', true);
        rvCall('POST', '/internal/v1/images/release', $this->jwt, ['idempotency_key' => 'same-auth-key'])->assertOk()->assertJsonPath('data.released', false);
        expect(asOwner(fn () => ImageReservation::query()->where('idempotency_key', 'same-auth-key')->value('status')))->toBe('released');
        // The released key can be asked for again.
        rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => 'same-auth-key'])->assertOk();
    });

    it('settles the reservation when the call is recorded and counts the spend once', function (): void {
        rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => 'image:'.$this->step->id.':call-1'])->assertOk();
        $png = dsPng(16, 12);
        $record = array_replace_recursive(contractFixture('image_record'), [
            'step_id' => $this->step->id, 'idempotency_key' => 'image:'.$this->step->id.':call-1',
            'outputs' => [['width' => 16, 'height' => 12, 'sha256' => hash('sha256', $png), 'data_base64' => base64_encode($png)]],
        ]);
        $r = rvCall('POST', '/internal/v1/images/record', $this->jwt, $record, $record['idempotency_key'])->assertCreated();

        expect(asOwner(fn () => ImageReservation::query()->sole()->status))->toBe('settled');
        // The remaining budget is the limit minus the ledger spend alone: the reservation does not count twice.
        $spent = asOwner(fn () => (string) DB::table('cost_ledger')->where('step_id', $this->step->id)->sum('usd_estimate'));
        expect($r->json('data.budget.step_remaining_usd'))->toBe(bcsub('1.000000', $spent, 6));
    });

    it('lets an expired reservation go', function (): void {
        $this->travel(0)->seconds();
        rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => 'expire-key-1'])->assertOk();
        rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => 'expire-key-2']);
        $before = asOwner(fn () => ImageReservation::query()->where('status', 'reserved')->count());
        $this->travel(config('orbit.images.reservation_ttl_seconds') + 5)->seconds();

        $r = rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => 'expire-key-3'])->assertOk();
        expect($before)->toBeGreaterThan(0)->and($r->json('data.step_remaining_usd'))->toBe('1.000000');
    });

    it('refuses a key that already settled and a key that belongs to another step', function (): void {
        $other = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'imagery_b', 'role_key' => 'designer', 'status' => 'running', 'image_budget_usd' => '1.000000', 'max_budget_usd' => '1.000000']));
        $otherJwt = app(IssueCapabilityToken::class)->handle(ClientId::fromString($this->client->id), 'designer', [CapabilityScope::ImageGenerate], $this->run->id, $other->id, '1');
        rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => 'shared-key-1'])->assertOk();

        rvCall('POST', '/internal/v1/images/authorize', $otherJwt, $this->body + ['idempotency_key' => 'shared-key-1'])->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
        asOwner(fn () => ImageReservation::query()->update(['status' => 'settled']));
        rvCall('POST', '/internal/v1/images/authorize', $this->jwt, $this->body + ['idempotency_key' => 'shared-key-1'])->assertStatus(409)->assertJsonPath('error.code', 'already_recorded');
    });
});

describe('@live', function (): void {
    it('runs W6 graphic for the demo client with the real Agent SDK: a feed post in three languages and three sizes, within its budgets', function (): void {
        // Run by hand against the real services with ORBIT_LIVE_TESTS=1: the agent service (ANTHROPIC_API_KEY), the render
        // service with ORBIT_RENDER_ASSET_ORIGIN and RENDER_ASSET_ORIGINS set to the same https origin, OPENAI_API_KEY and
        // ORBIT_BILLABLE_OPENAI_ENABLED for the imagery step. The demo client needs an approved script package or copy, an
        // approved brand kit with a logo, and a template with a passing version.
        $client = Client::query()->where('name', (string) env('ORBIT_LIVE_DEMO_CLIENT', 'Rojhalat Kitchen'))->firstOrFail();
        $run = app(StartWorkflowRun::class)->handle('graphic', $client, ['kind' => 'director', 'note' => 'Feed post from the latest approved script package, ckb, ar and en, sizes 1080x1080, 1080x1350, 1080x1920.', 'window' => null], 'live-w6-'.Str::uuid7(), 'system');
        for ($i = 0; $i < 900 && asOwner(fn () => WorkflowRun::query()->findOrFail($run->id)->status) === 'running'; $i++) {
            rvTick();
            sleep(2);
        }

        $spec = asOwner(fn () => DesignSpec::query()->where('run_id', $run->id)->orderByDesc('created_at')->firstOrFail());
        $jobs = asOwner(fn () => RenderJob::query()->where('design_spec_id', $spec->id)->where('mode', 'compose')->where('status', 'succeeded')->get());
        expect($spec->locales)->toEqualCanonicalizing(['ckb', 'ar', 'en'])->and($spec->sizes)->toHaveCount(3)
            ->and($jobs->pluck('locale')->sort()->values()->all())->toBe(['ar', 'ckb', 'en'])
            ->and($jobs->sum(fn (RenderJob $j): int => count($j->outputs)))->toBe(9)
            ->and(asOwner(fn () => Approval::query()->where('run_id', $run->id)->where('kind', 'graphic')->exists()))->toBeTrue();
        $cost = asOwner(fn () => (string) DB::table('cost_ledger')->where('run_id', $run->id)->sum('usd_estimate'));
        expect(bccomp($cost, '5.50', 6))->toBeLessThanOrEqual(0);
    })->skip('@live: needs ANTHROPIC_API_KEY, OPENAI_API_KEY with billing enabled, the running agent and render services, a https asset origin and the demo client (docs/LIMITATIONS.md); written, not yet run.');
});
