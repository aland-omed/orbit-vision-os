<?php

declare(strict_types=1);

use App\Modules\Creative\Application\MergeTemplateTask;
use App\Modules\Creative\Application\RecoverTemplateTasks;
use App\Modules\Creative\Application\RunTemplateTask;
use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Creative\Infrastructure\TemplatesRepo;
use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Creative\Infrastructure\TemplateVersion;
use App\Modules\Creative\Jobs\RunTemplateTaskJob;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Infrastructure\BrandKit;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;

const T_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

function sh(string $cwd, string ...$args): string
{
    $p = new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@t', '-c', 'commit.gpgsign=false', ...$args], $cwd, ['GIT_CONFIG_GLOBAL' => '/dev/null', 'PATH' => (string) getenv('PATH'), 'HOME' => sys_get_temp_dir()]);
    $p->mustRun();

    return trim($p->getOutput());
}

/** A throwaway templates repository holding one template, demo_feed_v1. Returns its path. */
function makeTemplatesRepo(): string
{
    $dir = sys_get_temp_dir().'/orbit-trepo-'.Str::random(10);
    mkdir($dir.'/templates/demo_feed_v1/fixtures', 0775, true);
    $t = $dir.'/templates/demo_feed_v1';
    file_put_contents("{$t}/template.json", json_encode(['key' => 'demo_feed_v1', 'title' => 'Demo feed', 'kind' => 'feed_post', 'sizes' => [['w' => 1080, 'h' => 1080]], 'scale' => 2, 'locales' => ['ckb', 'ar', 'en']]));
    file_put_contents("{$t}/template.html", '<p data-param="headline"></p>');
    file_put_contents("{$t}/template.css", 'p { margin-left: 8px; }');
    file_put_contents("{$t}/params.schema.json", '{"type":"object"}');
    file_put_contents("{$t}/fixture.json", '{"headline":{"text":"Hi","lang":"en","dir":"ltr"}}');
    file_put_contents($dir.'/README.md', 'repo');
    sh($dir, 'init', '-q', '-b', 'main');
    sh($dir, 'add', '-A');
    sh($dir, 'commit', '-q', '-m', 'seed');

    return $dir;
}

/** What the render service would answer for a commit: a fixture passes when its golden is committed. */
function fakeRenderForRepo(string $repo): void
{
    $answer = function (Request $request) use ($repo) {
        $key = (string) $request['template_key'];
        $commit = (string) $request['template_version'];
        $results = [];
        foreach (['ckb', 'ar', 'en'] as $locale) {
            $has = (new Process(['git', 'cat-file', '-e', "{$commit}:templates/{$key}/goldens/{$locale}-1080x1080.png"], $repo))->run() === 0;
            $results[] = [
                'locale' => $locale, 'size' => '1080x1080', 'status' => $has ? 'pass' : 'fail',
                'failures' => $has ? [] : ['no golden stored for this fixture'], 'warnings' => [],
                'slot_integrity' => ['equal' => true, 'slots' => []], 'fonts' => ['custom_only' => true, 'system' => []], 'glyphs' => ['missing' => []],
                'golden' => ['present' => $has, 'differing_pixels' => 0, 'total_pixels' => 1, 'ratio' => 0, 'status' => $has ? 'pass' : 'missing'],
                'png_base64' => T_PNG.'',
            ];
        }
        $pass = count(array_filter($results, fn ($r) => $r['status'] === 'pass')) === 3;

        return Http::response(['ok' => true, 'error' => null, 'data' => ['template_key' => $key, 'template_version' => $commit, 'status' => $pass ? 'pass' : 'fail', 'passed' => 0, 'total' => 3, 'chromium' => '1', 'results' => $results]]);
    };
    $listing = function (Request $request) use ($repo) {
        $commit = (string) ($request['version'] ?? sh($repo, 'rev-parse', 'HEAD'));
        $entries = [];
        foreach (explode("\n", sh($repo, 'ls-tree', '--name-only', $commit, 'templates/')) as $d) {
            $key = basename($d);
            $entries[] = ['key' => $key, 'title' => ucfirst($key), 'kind' => 'feed_post', 'scale' => 2, 'locales' => ['ckb', 'ar', 'en'], 'sizes' => [['w' => 1080, 'h' => 1080]], 'schema' => ['type' => 'object']];
        }

        return Http::response(['ok' => true, 'error' => null, 'data' => ['commit' => $commit, 'templates' => $entries]]);
    };
    Http::fake([
        '*:4200/fixtures' => $answer,
        '*:4200/templates*' => $listing,
    ]);
}

function resetHttp(string $repo, bool $health = true): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    fakeRenderForRepo($repo);
    if ($health) {
        Http::fake(['*:4101/health' => Http::response(['status' => 'ok', 'codex' => ['ready' => true, 'reason' => null, 'test_mode' => false, 'model' => 'codex-test']])]);
    }
}

const USAGE = ['input_tokens' => 1000, 'cached_input_tokens' => 200, 'cache_write_input_tokens' => 0, 'output_tokens' => 500, 'reasoning_output_tokens' => 100];

/**
 * Fakes the Codex worker: $edit(worktree, key) edits the worktree like Codex would; returns the worker's data.
 *
 * @param  Closure(string $worktree, string $key): list<string>  $edit  returns the files it changed
 * @param  array<string, mixed>  $over
 */
function fakeWorker(Closure $edit, array $over = []): void
{
    resetHttp((string) config('orbit.templates.repo_path'));
    Http::fake([
        '*:4101/codex/tasks' => function (Request $request) use ($edit, $over) {
            $b = $request->data();
            $files = $edit((string) config('orbit.templates.repo_path').'/'.$b['workdir'], (string) $b['template_key']);

            return Http::response(['ok' => true, 'data' => $over + [
                'task_id' => $b['task_id'], 'status' => 'completed', 'thread_id' => 'th_1', 'model' => 'codex-test', 'usage' => USAGE, 'error' => null, 'files_touched' => $files, 'events' => [],
                'output' => ['files_changed' => $files, 'template_version_notes' => 'done', 'fixture_results' => [], 'risks' => []],
            ]]);
        },
    ]);
}

/** @return list<string> */
function writeNewTemplate(string $wt, string $key): array
{
    $dir = "{$wt}/templates/{$key}";
    mkdir($dir.'/fixtures', 0775, true);
    $files = [];
    foreach (['template.html' => '<p data-param="headline"></p>', 'template.css' => 'p{margin-inline-start:8px}', 'params.schema.json' => '{"type":"object"}', 'fixture.json' => '{}',
        'template.json' => json_encode(['key' => $key, 'title' => 'T', 'kind' => 'feed_post', 'sizes' => [['w' => 1080, 'h' => 1080]], 'scale' => 2, 'locales' => ['ckb', 'ar', 'en']])] as $f => $c) {
        file_put_contents("{$dir}/{$f}", $c);
        $files[] = "templates/{$key}/{$f}";
    }

    return $files;
}

function approvedBrandKit(string $clientId, User $by): BrandKit
{
    return asOwner(fn () => BrandKit::query()->create([
        'id' => (string) Str::uuid7(), 'client_id' => $clientId, 'lineage_id' => (string) Str::uuid7(), 'version' => 1, 'created_by' => $by->id, 'created_at' => now(),
        'approved_by' => $by->id, 'approved_at' => now(), 'status' => 'approved',
        'colors' => ['primary' => '#0b6e4f'], 'typography' => ['headline' => 'Vazirmatn'], 'restrictions' => ['no people'], 'disclaimers' => [], 'languages' => ['ckb', 'en'], 'logo_asset_ids' => [], 'tone' => 'warm',
    ]));
}

beforeEach(function (): void {
    $this->withHeader('Accept', 'application/json');
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->repoPath = makeTemplatesRepo();
    config([
        'orbit.templates.repo_path' => $this->repoPath,
        'orbit.execution_mode' => 'api',
        'orbit.billing.providers.openai' => true,
        'orbit.codex.rates_usd_per_mtok' => ['input' => null, 'cached_input' => null, 'output' => null],
    ]);
    $this->repo = new TemplatesRepo($this->repoPath);
    $this->app->instance(TemplatesRepo::class, $this->repo);
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->client = makeClient('Acme Secret Bakery');
    approvedBrandKit($this->client->id, $this->owner);
    resetHttp($this->repoPath);
});

afterEach(function (): void {
    (new Process(['rm', '-rf', $this->repoPath]))->run();
});

function createBuild(object $t, string $idem = 'build-key-0001', array $over = []): TestResponse
{
    return $t->actingAs($t->owner)->withHeader('Idempotency-Key', $idem)->postJson('/api/v1/template-tasks', $over + [
        'kind' => 'build', 'template_key' => 'acme_feed_v1', 'client_id' => $t->client->id, 'template_kind' => 'feed_post',
    ]);
}

function runTask(string $id): TemplateTask
{
    app(RunTemplateTask::class)->handle($id);

    return asOwner(fn () => TemplateTask::query()->findOrFail($id));
}

it('creates a queued build task whose spec holds the brand kit and no client facts, and queues one job', function (): void {
    Queue::fake();
    $r = createBuild($this)->assertCreated()->assertJsonPath('data.task.status', 'queued')->assertJsonPath('data.task.kind', 'build');
    $task = asOwner(fn () => TemplateTask::query()->findOrFail($r->json('data.task.id')));

    expect($task->base_commit)->toBe(sh($this->repoPath, 'rev-parse', 'HEAD'))
        ->and($task->branch)->toBe("task/{$task->id}")
        ->and($task->spec['brand_kit'])->toEqual(['colors' => ['primary' => '#0b6e4f'], 'typography' => ['headline' => 'Vazirmatn'], 'tone' => 'warm', 'languages' => ['ckb', 'en'], 'restrictions' => ['no people'], 'disclaimers' => []])
        ->and(json_encode($task->spec))->not->toContain('Acme')->not->toContain($this->client->id);
    Queue::assertPushed(RunTemplateTaskJob::class, 1);
    // Nothing touched the repository yet.
    expect(is_dir($this->repoPath.'/.worktrees'))->toBeFalse();
});

it('is idempotent on the key and refuses the same key for another task', function (): void {
    Queue::fake();
    $first = createBuild($this)->assertCreated()->json('data.task.id');
    createBuild($this)->assertOk()->assertJsonPath('data.task.id', $first);
    createBuild($this, 'build-key-0001', ['template_key' => 'other_feed_v1'])->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    expect(asOwner(fn () => TemplateTask::query()->count()))->toBe(1);
    Queue::assertPushed(RunTemplateTaskJob::class, 1);
});

it('refuses requests that cannot be a sound task', function (): void {
    Queue::fake();
    $noKit = makeClient('No kit');
    $x = createBuild($this, 'build-key-0002', ['client_id' => $noKit->id]);
    $x->assertStatus(422)->assertJsonPath('error.code', 'brand_kit_not_approved');
    createBuild($this, 'build-key-0003', ['template_key' => 'demo_feed_v1'])->assertStatus(422)->assertJsonPath('error.code', 'template_exists');
    $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'repair-key-001')->postJson('/api/v1/template-tasks', ['kind' => 'repair', 'template_key' => 'demo_feed_v1', 'finding' => ['summary' => 'overlap']])
        ->assertStatus(422)->assertJsonPath('error.code', 'no_screenshot');
    $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'lint-key-00001')->postJson('/api/v1/template-tasks', ['kind' => 'lint', 'template_key' => 'missing_v1'])
        ->assertStatus(404)->assertJsonPath('error.code', 'template_not_found');
    $this->actingAs($this->owner)->withoutHeader('Idempotency-Key')->postJson('/api/v1/template-tasks', ['kind' => 'lint', 'template_key' => 'demo_feed_v1'])->assertStatus(422);
    $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'bad-kind-0001')->postJson('/api/v1/template-tasks', ['kind' => 'delete', 'template_key' => 'demo_feed_v1'])->assertStatus(422);
    expect(asOwner(fn () => TemplateTask::query()->count()))->toBe(0);
});

it('requires approve-creative to create, merge or reject, and signs-in to read', function (): void {
    Queue::fake();
    $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
    $this->getJson('/api/v1/template-tasks')->assertUnauthorized();
    $this->actingAs($producer)->withHeader('Idempotency-Key', 'build-key-0009')->postJson('/api/v1/template-tasks', ['kind' => 'lint', 'template_key' => 'demo_feed_v1'])->assertForbidden();
    $this->actingAs($producer)->postJson('/api/v1/template-tasks/'.Str::uuid().'/merge')->assertForbidden();
    $this->actingAs($producer)->postJson('/api/v1/template-tasks/'.Str::uuid().'/reject')->assertForbidden();
    $this->actingAs($producer)->getJson('/api/v1/template-tasks')->assertOk();
});

it('answers not_configured in labelled test mode when OpenAI billing is off: no worker call, no worktree, no diff', function (): void {
    Queue::fake();
    config(['orbit.billing.providers.openai' => false]);
    resetHttp($this->repoPath);
    $id = createBuild($this)->json('data.task.id');
    $task = runTask($id);

    expect($task->status)->toBe('failed')->and($task->failure_code)->toBe('not_configured')->and($task->test_mode)->toBeTrue()
        ->and($task->diff)->toBeNull()->and($task->files_changed)->toBeNull()->and($task->head_commit)->toBeNull();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), ':4101'));
    expect(is_dir($this->repoPath.'/.worktrees/'.$id))->toBeFalse()
        ->and(asOwner(fn () => TemplateVersion::query()->count()))->toBe(0)
        ->and(asOwner(fn () => DB::table('events')->where('type', 'codex.task.failed')->where('payload->task_id', $id)->count()))->toBe(1);
});

it('shows the worker answering not_configured as a labelled test-mode failure, never a diff', function (): void {
    Queue::fake();
    resetHttp($this->repoPath);
    Http::fake(['*:4101/codex/tasks' => Http::response(['ok' => false, 'error' => ['code' => 'not_configured', 'reason' => 'no_codex_key', 'test_mode' => true, 'message' => 'test mode']], 409)]);
    $task = runTask(createBuild($this)->json('data.task.id'));
    expect($task->status)->toBe('failed')->and($task->failure_code)->toBe('not_configured')->and($task->test_mode)->toBeTrue()->and($task->diff)->toBeNull();
    expect(sh($this->repoPath, 'branch', '--list', 'task/*'))->toBe('');
});

it('runs a build on a branch: diff, fixtures, usage; needs a human for goldens; main is untouched', function (): void {
    Queue::fake();
    config(['orbit.codex.rates_usd_per_mtok' => ['input' => '2.00', 'cached_input' => '0.50', 'output' => '8.00']]);
    fakeWorker(fn (string $wt, string $key) => writeNewTemplate($wt, $key));
    $id = createBuild($this)->json('data.task.id');
    $main = sh($this->repoPath, 'rev-parse', 'HEAD');
    $task = runTask($id);

    expect($task->status)->toBe('needs_review')->and($task->review_reason)->toBe('golden_review')
        ->and($task->files_changed)->toHaveCount(5)
        ->and($task->diff)->toContain('+++ b/templates/acme_feed_v1/template.css')->toContain('margin-inline-start')
        ->and($task->head_commit)->not->toBe($main)
        ->and($task->before_report)->toBeNull()
        ->and($task->after_report['status'])->toBe('fail')->and($task->after_report['results'])->toHaveCount(3)
        ->and($task->usage['output_tokens'])->toBe(500)->and($task->model)->toBe('codex-test')->and($task->thread_id)->toBe('th_1');
    // Main never moved; the work is on the task branch only.
    expect(sh($this->repoPath, 'rev-parse', 'HEAD'))->toBe($main)
        ->and(sh($this->repoPath, 'rev-parse', "task/{$id}"))->toBe($task->head_commit)
        ->and(file_exists($this->repoPath.'/templates/acme_feed_v1/template.css'))->toBeFalse()
        ->and(sh($this->repoPath, 'status', '--porcelain'))->toBe('');
    // Cost row from the turn.completed usage at the configured rates: (800*2 + 200*0.5 + 500*8) = 5700 micro-USD.
    $row = asOwner(fn () => DB::table('cost_ledger')->where('idempotency_key', "codex-task:{$id}")->first());
    expect($row->usd_estimate)->toBe('0.005700')->and($row->operation)->toBe('codex.task')->and($row->provider)->toBe('openai')
        ->and($row->client_id)->toBe($this->client->id)->and($row->input_tokens)->toBe(800)->and($row->cache_read_tokens)->toBe(200)
        ->and($task->accounting_status)->toBe('estimated')->and($task->usd_estimate)->toBe('0.005700');
    $types = asOwner(fn () => DB::table('events')->where('payload->task_id', $id)->orderBy('seq')->pluck('type')->all());
    expect($types)->toBe(['codex.task.started', 'codex.file.changed', 'codex.file.changed', 'codex.file.changed', 'codex.file.changed', 'codex.file.changed', 'codex.task.completed']);
});

it('writes no ledger row and says unknown when no rate is configured', function (): void {
    Queue::fake();
    fakeWorker(fn (string $wt, string $key) => writeNewTemplate($wt, $key));
    $id = createBuild($this)->json('data.task.id');
    $task = runTask($id);
    expect($task->usage['input_tokens'])->toBe(1000)->and($task->accounting_status)->toBe('unknown')->and($task->usd_estimate)->toBeNull()
        ->and(asOwner(fn () => DB::table('cost_ledger')->where('idempotency_key', "codex-task:{$id}")->count()))->toBe(0);
});

it('stores native Codex usage without inventing an API charge even when rates exist', function (): void {
    Queue::fake();
    config(['orbit.execution_mode' => 'subscription_only', 'orbit.native_subscriptions_enabled' => true,
        'orbit.billing.providers.openai' => false,
        'orbit.codex.rates_usd_per_mtok' => ['input' => '2.00', 'output' => '8.00']]);
    fakeWorker(fn (string $wt, string $key) => writeNewTemplate($wt, $key));
    $id = createBuild($this)->json('data.task.id');
    $task = runTask($id);
    expect($task->usage['input_tokens'])->toBe(1000)->and($task->accounting_status)->toBe('unknown')
        ->and($task->usd_estimate)->toBeNull()
        ->and(asOwner(fn () => DB::table('cost_ledger')->where('idempotency_key', "codex-task:{$id}")->count()))->toBe(0);
});

it('merges a build after the owner accepts the goldens: fast-forward, one version, worktree gone', function (): void {
    Queue::fake();
    fakeWorker(fn (string $wt, string $key) => writeNewTemplate($wt, $key));
    $id = createBuild($this)->json('data.task.id');
    $task = runTask($id);
    $main = sh($this->repoPath, 'rev-parse', 'HEAD');

    $this->actingAs($this->owner)->postJson("/api/v1/template-tasks/{$id}/merge")->assertStatus(422)->assertJsonPath('error.code', 'goldens_need_approval');
    expect(sh($this->repoPath, 'rev-parse', 'HEAD'))->toBe($main);

    $r = $this->actingAs($this->owner)->postJson("/api/v1/template-tasks/{$id}/merge", ['accept_goldens' => true]);
    $r->assertOk()->assertJsonPath('data.task.status', 'merged');
    $newMain = sh($this->repoPath, 'rev-parse', 'HEAD');
    $merged = asOwner(fn () => TemplateTask::query()->findOrFail($id));
    // Fast-forward: history only grew, the seed commit is an ancestor, the task commit and the golden commit are on main.
    expect($newMain)->toBe($merged->head_commit)->not->toBe($main)
        ->and((new Process(['git', 'merge-base', '--is-ancestor', $main, $newMain], $this->repoPath))->run())->toBe(0)
        ->and(sh($this->repoPath, 'rev-list', '--count', "{$main}..{$newMain}"))->toBe('2')
        ->and(sh($this->repoPath, 'log', '-1', '--format=%an'))->toBe($this->owner->name)
        ->and(file_exists($this->repoPath.'/templates/acme_feed_v1/goldens/ckb-1080x1080.png'))->toBeTrue()
        ->and(sh($this->repoPath, 'status', '--porcelain'))->toBe('')
        ->and(is_dir($this->repoPath.'/.worktrees/'.$id))->toBeFalse()
        ->and(sh($this->repoPath, 'branch', '--list', 'task/*'))->toBe('');
    $version = asOwner(fn () => TemplateVersion::query()->findOrFail($merged->merged_version_id));
    $template = asOwner(fn () => Template::query()->findOrFail($version->template_id));
    expect($version->source)->toBe('codex')->and($version->task_id)->toBe($id)->and($version->commit_sha)->toBe($newMain)
        ->and($version->fixture_status)->toBe('pass')->and($version->fixtures_passed)->toBe(3)->and($version->merged_by)->toBe($this->owner->id)->and($version->merged_at)->not->toBeNull()
        ->and($version->version)->toBe(1)->and($template->key)->toBe('acme_feed_v1')->and($template->client_id)->toBe($this->client->id)
        ->and($merged->decided_by)->toBe($this->owner->id);
    expect($r->json('data.task.merged_version_id'))->toBe($version->id);

    // Merging again changes nothing (idempotent).
    $this->actingAs($this->owner)->postJson("/api/v1/template-tasks/{$id}/merge", ['accept_goldens' => true])->assertOk();
    expect(asOwner(fn () => TemplateVersion::query()->count()))->toBe(1)->and(sh($this->repoPath, 'rev-parse', 'HEAD'))->toBe($newMain);
});

it('runs a repair with before and after renders; a passing branch merges without goldens', function (): void {
    Queue::fake();
    // The existing template already has goldens, so its fixtures pass before and after the repair.
    mkdir($this->repoPath.'/templates/demo_feed_v1/goldens', 0775, true);
    foreach (['ckb', 'ar', 'en'] as $l) {
        file_put_contents($this->repoPath."/templates/demo_feed_v1/goldens/{$l}-1080x1080.png", base64_decode(T_PNG));
    }
    sh($this->repoPath, 'add', '-A');
    sh($this->repoPath, 'commit', '-q', '-m', 'goldens');
    fakeWorker(function (string $wt, string $key): array {
        file_put_contents("{$wt}/templates/{$key}/template.css", 'p { margin-inline-start: 8px; }');

        return ["templates/{$key}/template.css"];
    });
    $shot = UploadedFile::fake()->createWithContent('shot.png', base64_decode(T_PNG));
    $res = $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'repair-key-002')->post('/api/v1/template-tasks', [
        'kind' => 'repair', 'template_key' => 'demo_feed_v1', 'screenshot' => $shot,
        'finding' => ['summary' => 'Headline overlaps body', 'locale' => 'en', 'size' => '1080x1080', 'severity' => 'high'],
    ], ['Accept' => 'application/json'])->assertCreated();
    $id = $res->json('data.task.id');
    $task = runTask($id);

    expect($task->status)->toBe('succeeded')->and($task->review_reason)->toBeNull()
        ->and($task->before_report['status'])->toBe('pass')->and($task->before_report['commit'])->toBe($task->base_commit)
        ->and($task->after_report['status'])->toBe('pass')->and($task->diff)->toContain('-p { margin-left: 8px; }')->toContain('+p { margin-inline-start: 8px; }')
        ->and($task->spec['finding']['summary'])->toBe('Headline overlaps body')->and($task->spec['fixture_params'])->toHaveKey('headline');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), ':4101') && str_ends_with((string) $r['screenshot_path'], "orbit/template-tasks/{$id}/screenshot.png") && $r->header('Idempotency-Key') === ["codex:{$id}"]);

    $detail = $this->actingAs($this->owner)->getJson("/api/v1/template-tasks/{$id}")->assertOk();
    expect($detail->json('data.task.before.results'))->toHaveCount(3)->and($detail->json('data.task.after.status'))->toBe('pass')
        ->and($detail->json('data.task.diff'))->toContain('margin-inline-start')
        ->and(collect($detail->json('data.task.events'))->pluck('type')->all())->toContain('codex.task.started', 'codex.task.completed');
    $this->get("/api/v1/template-tasks/{$id}/fixtures/before/ckb/1080x1080/image")->assertOk()->assertHeader('content-type', 'image/png');
    $this->get("/api/v1/template-tasks/{$id}/fixtures/after/ckb/1080x1080/image")->assertOk();
    $this->get("/api/v1/template-tasks/{$id}/fixtures/after/fr/1080x1080/image")->assertNotFound();

    $this->actingAs($this->owner)->postJson("/api/v1/template-tasks/{$id}/merge")->assertOk()->assertJsonPath('data.task.status', 'merged');
    $version = asOwner(fn () => TemplateVersion::query()->where('task_id', $id)->sole());
    expect($version->commit_sha)->toBe(sh($this->repoPath, 'rev-parse', 'HEAD'))->and(sh($this->repoPath, 'show', 'HEAD:templates/demo_feed_v1/template.css'))->toBe('p { margin-inline-start: 8px; }');
});

it('refuses to merge a branch whose fixtures fail for more than goldens', function (): void {
    Queue::fake();
    fakeWorker(fn (string $wt, string $key) => writeNewTemplate($wt, $key));
    $id = createBuild($this)->json('data.task.id');
    runTask($id);
    asOwner(function () use ($id): void {
        $t = TemplateTask::query()->findOrFail($id);
        $report = $t->after_report;
        $report['results'][0]['failures'] = ['no golden stored for this fixture', 'glyphs missing'];
        $t->forceFill(['after_report' => $report])->save();
    });
    $this->actingAs($this->owner)->postJson("/api/v1/template-tasks/{$id}/merge", ['accept_goldens' => true])->assertStatus(422)->assertJsonPath('error.code', 'fixtures_failing');
    expect(asOwner(fn () => TemplateTask::query()->findOrFail($id)->status))->toBe('needs_review');
});

it('refuses a stale merge when main moved, and never rewrites main', function (): void {
    Queue::fake();
    fakeWorker(fn (string $wt, string $key) => writeNewTemplate($wt, $key));
    $id = createBuild($this)->json('data.task.id');
    runTask($id);
    file_put_contents($this->repoPath.'/README.md', 'changed by someone else');
    sh($this->repoPath, 'add', '-A');
    sh($this->repoPath, 'commit', '-q', '-m', 'other work');
    $main = sh($this->repoPath, 'rev-parse', 'HEAD');

    $this->actingAs($this->owner)->postJson("/api/v1/template-tasks/{$id}/merge", ['accept_goldens' => true])->assertStatus(409)->assertJsonPath('error.code', 'stale_base');
    expect(sh($this->repoPath, 'rev-parse', 'HEAD'))->toBe($main)->and(asOwner(fn () => TemplateVersion::query()->count()))->toBe(0);
});

it('rejects a task: worktree and branch are discarded, main is untouched, the diff stays as the record', function (): void {
    Queue::fake();
    fakeWorker(fn (string $wt, string $key) => writeNewTemplate($wt, $key));
    $id = createBuild($this)->json('data.task.id');
    runTask($id);
    $main = sh($this->repoPath, 'rev-parse', 'HEAD');

    $this->actingAs($this->owner)->postJson("/api/v1/template-tasks/{$id}/reject", ['reason' => 'Wrong look'])->assertOk()->assertJsonPath('data.task.status', 'rejected');
    $task = asOwner(fn () => TemplateTask::query()->findOrFail($id));
    expect(sh($this->repoPath, 'rev-parse', 'HEAD'))->toBe($main)->and(sh($this->repoPath, 'branch', '--list', 'task/*'))->toBe('')
        ->and(is_dir($this->repoPath.'/.worktrees/'.$id))->toBeFalse()
        ->and($task->diff)->toContain('template.css')->and($task->decision_note)->toBe('Wrong look')->and($task->decided_by)->toBe($this->owner->id)
        ->and(asOwner(fn () => TemplateVersion::query()->count()))->toBe(0);
    $this->actingAs($this->owner)->postJson("/api/v1/template-tasks/{$id}/merge", ['accept_goldens' => true])->assertStatus(409)->assertJsonPath('error.code', 'not_mergeable');
});

it('fails a task whose Codex edit leaves templates/<key>/ and discards everything', function (): void {
    Queue::fake();
    fakeWorker(function (string $wt, string $key): array {
        writeNewTemplate($wt, $key);
        file_put_contents("{$wt}/README.md", 'pwned');

        return ['README.md'];
    });
    $id = createBuild($this)->json('data.task.id');
    $main = sh($this->repoPath, 'rev-parse', 'HEAD');
    $task = runTask($id);
    expect($task->status)->toBe('failed')->and($task->failure_code)->toBe('disallowed_paths')->and($task->diff)->toBeNull()
        ->and(sh($this->repoPath, 'rev-parse', 'HEAD'))->toBe($main)->and(sh($this->repoPath, 'branch', '--list', 'task/*'))->toBe('')->and(is_dir($this->repoPath.'/.worktrees/'.$id))->toBeFalse();
    // Usage was still reported, so it is recorded: money spent is never dropped.
    expect($task->usage['input_tokens'])->toBe(1000);
});

it('fails a task that wrote a symlink, a golden or an oversized file', function (): void {
    Queue::fake();
    foreach (['symlink', 'golden', 'big'] as $i => $case) {
        fakeWorker(function (string $wt, string $key) use ($case): array {
            $files = writeNewTemplate($wt, $key);
            match ($case) {
                'symlink' => (function () use ($wt, $key): void {
                    unlink("{$wt}/templates/{$key}/template.css");
                    symlink('/etc/passwd', "{$wt}/templates/{$key}/template.css");
                })(),
                'golden' => (function () use ($wt, $key): void {
                    mkdir("{$wt}/templates/{$key}/goldens", 0775, true);
                    file_put_contents("{$wt}/templates/{$key}/goldens/ckb-1080x1080.png", 'x');
                })(),
                'big' => file_put_contents("{$wt}/templates/{$key}/template.css", str_repeat('a', 300_000)),
            };

            return $files;
        });
        $task = runTask(createBuild($this, "case-key-000{$i}", ['template_key' => "case_{$case}_v1"])->json('data.task.id'));
        expect($task->status)->toBe('failed')->and($task->failure_code)->toBe('disallowed_paths');
    }
});

it('fails honestly: no change, invalid output, worker down, deadline, worker refusal', function (): void {
    Queue::fake();
    fakeWorker(fn () => [], ['output' => ['files_changed' => [], 'template_version_notes' => '', 'fixture_results' => [], 'risks' => []]]);
    expect(runTask(createBuild($this, 'fail-key-0001')->json('data.task.id')))->status->toBe('failed')->failure_code->toBe('no_changes');

    fakeWorker(fn () => [], ['status' => 'output_invalid', 'output' => null, 'error' => 'not json']);
    expect(runTask(createBuild($this, 'fail-key-0002', ['template_key' => 'two_feed_v1'])->json('data.task.id')))->failure_code->toBe('output_invalid');

    fakeWorker(fn () => [], ['status' => 'failed', 'output' => null, 'error' => 'deadline']);
    expect(runTask(createBuild($this, 'fail-key-0003', ['template_key' => 'three_feed_v1'])->json('data.task.id')))->failure_code->toBe('deadline');

    resetHttp($this->repoPath);
    Http::fake(['*:4101/codex/tasks' => Http::failedConnection()]);
    expect(runTask(createBuild($this, 'fail-key-0004', ['template_key' => 'four_feed_v1'])->json('data.task.id')))->failure_code->toBe('worker_unreachable');

    resetHttp($this->repoPath);
    Http::fake(['*:4101/codex/tasks' => Http::response(['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => 'workdir']], 422)]);
    expect(runTask(createBuild($this, 'fail-key-0005', ['template_key' => 'five_feed_v1'])->json('data.task.id')))->failure_code->toBe('worker_failed');
    expect(sh($this->repoPath, 'branch', '--list', 'task/*'))->toBe('');
});

it('blocks a task over the agency monthly budget before any worker call', function (): void {
    Queue::fake();
    config(['orbit.budgets.agency_monthly_usd' => '1.00']);
    $task = runTask(createBuild($this)->json('data.task.id'));
    expect($task->status)->toBe('failed')->and($task->failure_code)->toBe('budget_exceeded');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), ':4101'));
});

it('is safe to run twice: a second run of a finished task calls nothing', function (): void {
    Queue::fake();
    fakeWorker(fn (string $wt, string $key) => writeNewTemplate($wt, $key));
    $id = createBuild($this)->json('data.task.id');
    runTask($id);
    runTask($id);
    $sent = 0;
    Http::assertSent(function (Request $r) use (&$sent): bool {
        $sent += str_contains($r->url(), ':4101') ? 1 : 0;

        return true;
    });
    expect($sent)->toBe(1)->and(asOwner(fn () => DB::table('events')->where('type', 'codex.task.started')->where('payload->task_id', $id)->count()))->toBe(1);
});

it('queues a lost queued task again and takes over a task whose job died', function (): void {
    Queue::fake();
    $id = createBuild($this)->json('data.task.id');
    Queue::assertPushed(RunTemplateTaskJob::class, 1);
    asOwner(fn () => TemplateTask::query()->whereKey($id)->update(['created_at' => now()->subMinutes(5)]));
    expect(app(RecoverTemplateTasks::class)->handle())->toBe(1);
    Queue::assertPushed(RunTemplateTaskJob::class, 2);

    asOwner(fn () => TemplateTask::query()->whereKey($id)->update(['status' => 'running', 'started_at' => now()->subHours(1), 'updated_at' => now()->subHours(1)]));
    expect(app(RecoverTemplateTasks::class)->handle())->toBe(1);
    asOwner(fn () => TemplateTask::query()->whereKey($id)->update(['started_at' => now()->subHours(3), 'updated_at' => now()->subHours(3)]));
    app(RecoverTemplateTasks::class)->handle();
    expect(asOwner(fn () => TemplateTask::query()->findOrFail($id))->failure_code)->toBe('deadline');
});

it('lists tasks with the worker readiness and labels test mode', function (): void {
    Queue::fake();
    createBuild($this)->assertCreated();
    resetHttp($this->repoPath, false);
    Http::fake(['*:4101/health' => Http::response(['status' => 'ok', 'codex' => ['ready' => false, 'reason' => 'no_codex_key', 'test_mode' => true, 'model' => null]])]);
    $this->actingAs($this->owner)->getJson('/api/v1/template-tasks')->assertOk()
        ->assertJsonPath('data.worker', ['state' => 'test_mode', 'reason' => 'no_codex_key', 'model' => null])
        ->assertJsonPath('data.tasks.0.status', 'queued');
    resetHttp($this->repoPath, false);
    Http::fake(['*:4101/health' => Http::failedConnection()]);
    $this->actingAs($this->owner)->getJson('/api/v1/template-tasks?status=queued')->assertOk()->assertJsonPath('data.worker.state', 'unreachable');
    $this->actingAs($this->owner)->getJson('/api/v1/template-tasks/'.Str::uuid())->assertNotFound();
});

it('isolates client tasks by row-level security and keeps agency tasks visible', function (): void {
    Queue::fake();
    $other = makeClient('Other');
    $mine = createBuild($this)->json('data.task.id');
    $agency = $this->actingAs($this->owner)->withHeader('Idempotency-Key', 'lint-key-00007')->postJson('/api/v1/template-tasks', ['kind' => 'lint', 'template_key' => 'demo_feed_v1'])->json('data.task.id');
    $scope = app(DatabaseScope::class);

    $seenByOther = $scope->runAsClient(ClientId::fromString($other->id), fn () => TemplateTask::query()->pluck('id')->all());
    $seenByOwnerClient = $scope->runAsClient(ClientId::fromString($this->client->id), fn () => TemplateTask::query()->pluck('id')->all());
    expect($seenByOther)->toBe([$agency])->and($seenByOwnerClient)->toContain($mine, $agency)
        ->and($scope->runAsClient(ClientId::fromString($other->id), fn () => DB::table('template_tasks')->where('id', $mine)->count()))->toBe(0)
        ->and($scope->runAsClient(ClientId::fromString($other->id), fn () => DB::table('template_tasks')->where('id', $mine)->update(['status' => 'rejected'])))->toBe(0);
    expect(fn () => $scope->runAsClient(ClientId::fromString($other->id), fn () => DB::table('template_tasks')->where('id', $agency)->update(['status' => 'rejected'])))->not->toThrow(QueryException::class);
    expect(asOwner(fn () => TemplateTask::query()->findOrFail($agency)->status))->toBe('queued');
    expect(fn () => asOwner(fn () => DB::table('template_tasks')->delete()))->toThrow(QueryException::class);
    expect(fn () => asOwner(fn () => DB::table('template_tasks')->where('id', $mine)->update(['status' => 'failed'])))->toThrow(QueryException::class);
});

it('keeps merge for the human: no code path merges without a user', function (): void {
    expect((new ReflectionMethod(MergeTemplateTask::class, 'handle'))->getParameters()[1]->getType()?->getName())->toBe(User::class);
});
