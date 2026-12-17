<?php

declare(strict_types=1);

use App\Modules\Creative\Application\AuthorizeImageCall;
use App\Modules\Creative\Application\CreateTemplateTask;
use App\Modules\Creative\Application\RunTemplateTask;
use App\Modules\Creative\Domain\ImageRefused;
use App\Modules\Creative\Domain\TemplateTaskRefused;
use App\Modules\Creative\Infrastructure\TemplatesRepo;
use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Evals\Application\RunEval;
use App\Modules\Evals\Infrastructure\FakeReplayExecutor;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Publishing\Application\PublishPublication;
use App\Modules\Radar\Application\StartWeeklyRadar;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Domain\RequestRefused;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/phase6.php';

beforeEach(function (): void {
    // The repository is never touched while paused; a path that does not exist proves it.
    app()->instance(TemplatesRepo::class, new TemplatesRepo(sys_get_temp_dir().'/orbit-no-such-templates-repo'));
});

function pauseAgency(bool $paused): void
{
    asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => $paused]]));
}

function queuedCodexTask(?string $clientId = null): TemplateTask
{
    return asOwner(fn () => TemplateTask::query()->create([
        'id' => (string) Str::uuid7(), 'client_id' => $clientId, 'template_key' => 'pause_probe_v1', 'template_kind' => 'feed_post', 'kind' => 'lint', 'status' => 'queued',
        'idempotency_key' => 'pause-'.Str::random(12), 'request_hash' => str_repeat('a', 64), 'spec' => ['template_key' => 'pause_probe_v1'],
        'base_commit' => str_repeat('b', 40), 'branch' => 'task/x',
    ]));
}

it('pauses every spender: Codex, images, eval, radar and publish refuse; Director, step start and ad apply are proven in their own suites', function (): void {
    Http::preventStrayRequests();
    $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $client = makeClient('Paused spender client');
    pauseAgency(true);

    // Codex task: stays queued, the worker is never called, a paused event is recorded once.
    $task = queuedCodexTask();
    app(RunTemplateTask::class)->handle($task->id);
    app(RunTemplateTask::class)->handle($task->id);
    Http::assertNothingSent();
    expect(asOwner(fn () => TemplateTask::query()->find($task->id)?->status))->toBe('queued')
        ->and(asOwner(fn () => DB::table('events')->where('type', 'codex.task.paused')->where('payload->task_id', $task->id)->count()))->toBe(1);

    // Creating a Codex task is refused too.
    expect(fn () => app(CreateTemplateTask::class)->handle('pause-create-0001', null, ['kind' => 'lint', 'template_key' => 'pause_probe_v1'], null))->toThrow(TemplateTaskRefused::class, 'emergency stop');

    // Images authorize: refused before the step is even read.
    $claims = new CapabilityClaims((string) Str::uuid7(), ClientId::fromString($client->id), 'designer', [], (string) Str::uuid7(), (string) Str::uuid7(), '1', time() + 600);
    $in = ['operation' => 'image.generate', 'model' => 'gpt-image-1', 'size' => '1024x1024', 'quality' => 'low', 'n' => 1, 'prompt_chars' => 100];
    expect(fn () => app(AuthorizeImageCall::class)->handle($claims, $in))->toThrow(ImageRefused::class, 'emergency stop');

    // Eval run: refused whatever the executor.
    expect(fn () => app(RunEval::class)->handle('writer', new FakeReplayExecutor, null, $owner->id, CarbonImmutable::now()))->toThrow(RequestRefused::class, 'paused');

    // Radar start: no run is started, every active client is deferred.
    $before = asOwner(fn () => DB::table('workflow_runs')->count());
    $report = null;
    try {
        $report = app(StartWeeklyRadar::class)->start(CarbonImmutable::now());
    } catch (Throwable $e) {
        // A missing weekly_radar definition in the test database is also "nothing started".
    }
    expect(asOwner(fn () => DB::table('workflow_runs')->count()))->toBe($before);
    if ($report !== null) {
        expect($report['started'])->toBe([]);
    }

    // Publish: a scheduled, approved post is held; no platform call.
    $account = p6Account($client, 'instagram', true);
    $pub = p6Publication($client, $owner, $account, 'scheduled');
    expect(app(PublishPublication::class)->handle($pub->id)?->status)->toBe('scheduled');
    Http::assertNothingSent();

    // Director turns, step start and ad apply need heavy fixtures, so each is proven by a named test
    // in its own suite that exercises the real path while paused. Pin those exact tests so that
    // removing or renaming one fails here.
    foreach ([
        'tests/Feature/Director/DirectorSecurityReviewTest.php' => "it('ends a new turn with an ai_paused card and sends nothing while paused'",
        'tests/Feature/Workflows/DispatcherTest.php' => "it('starts nothing while AI work is paused and resumes when it is not'",
        'tests/Feature/Ads/AdsTest.php' => "it('refuses to apply while the emergency stop is on'",
        'tests/Feature/Ads/AdsTest.php ' => "it('re-reads the emergency stop right before the platform call and returns the change to approved (p8.security M3)'",
    ] as $file => $test) {
        expect(str_contains((string) file_get_contents(base_path(trim($file))), $test))->toBeTrue("{$file}: {$test}");
    }
});

it('a client pause holds that client Codex task but not another client', function (): void {
    Http::preventStrayRequests();
    $a = makeClient('Paused A');
    asOwner(fn () => DB::table('clients')->where('id', $a->id)->update(['ai_paused_at' => now()]));
    $task = queuedCodexTask($a->id);
    app(RunTemplateTask::class)->handle($task->id);
    Http::assertNothingSent();
    expect(asOwner(fn () => TemplateTask::query()->find($task->id)?->status))->toBe('queued');
});

it('a paused-then-resumed Codex task is claimed again (it only waited)', function (): void {
    Http::fake(['*' => Http::response(['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => 'x']], 422)]);
    pauseAgency(true);
    $task = queuedCodexTask();
    app(RunTemplateTask::class)->handle($task->id);
    expect(asOwner(fn () => TemplateTask::query()->find($task->id)?->status))->toBe('queued');
    pauseAgency(false);
    app(RunTemplateTask::class)->handle($task->id);
    expect(asOwner(fn () => TemplateTask::query()->find($task->id)?->status))->not->toBe('queued');
});
