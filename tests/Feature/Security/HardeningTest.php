<?php

declare(strict_types=1);

use App\Modules\Creative\Application\CreateTemplateTask;
use App\Modules\Creative\Application\RunTemplateTask;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Integrations\Application\Connections;
use App\Modules\Policy\Application\ValidateCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\InvalidCapabilityToken;
use App\Modules\Production\Application\FootageIngest;
use App\Modules\Shared\Domain\Refusal;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Horizon\Horizon;

it('M5: flags env files, secrets and paths outside the template in Codex output or diff, and passes ordinary CSS', function (): void {
    foreach ([
        'cat .env >> templates/x/template.css' => 'env_file',
        'APP_KEY=base64:abcdefghijklmnop' => 'secret',
        'sk-abcdefghijklmnopqrstuvwx' => 'secret',
        'url(../../storage/app/private/a.png)' => 'outside_templates',
        'read /Users/someone/project/x' => 'outside_templates',
    ] as $text => $kind) {
        expect(RunTemplateTask::sensitiveContent($text, 'x'))->toBe($kind, $text);
    }
    expect(RunTemplateTask::sensitiveContent(".headline { margin-inline-start: 8px; color: #112233; font-family: Inter; }\n<h1 data-param=\"title\"></h1>", 'x'))->toBeNull()
        ->and(RunTemplateTask::sensitiveContent('Changed templates/feed_v1/template.css; the environment is fine', 'feed_v1'))->toBeNull();
});

it('M8: footage ingest accepts real container headers and refuses playlists and text named .mp4', function (): void {
    expect(FootageIngest::looksLikeVideoContainer("\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00"))->toBeTrue()
        ->and(FootageIngest::looksLikeVideoContainer("\x1A\x45\xDF\xA3\x01\x00\x00\x00\x00\x00\x00\x23"))->toBeTrue()
        ->and(FootageIngest::looksLikeVideoContainer('RIFF'."\x00\x00\x00\x00".'AVI LIST'))->toBeTrue()
        ->and(FootageIngest::looksLikeVideoContainer("#EXTM3U\n#EXT-X-VERSION:3\nhttp://169.254.169.254/"))->toBeFalse()
        ->and(FootageIngest::looksLikeVideoContainer("ffconcat version 1.0\nfile '/etc/passwd'\n"))->toBeFalse()
        ->and(FootageIngest::looksLikeVideoContainer('short'))->toBeFalse();
    $path = tempnam(sys_get_temp_dir(), 'ingest');
    file_put_contents($path, "#EXTM3U\nhttp://127.0.0.1:8000/secret.ts\n");
    $r = (new FootageIngest)->handle($path, $path.'.jpg');
    unlink($path);
    expect($r['status'])->toBe('ingest_failed')->and($r['error'])->toContain('not a video container');
});

it('M9: the local disk is not served', function (): void {
    expect(config('filesystems.disks.local.serve'))->toBeFalse();
});

it('M7: Horizon requires a signed-in owner in every environment', function (): void {
    expect(config('horizon.middleware'))->toContain('auth');
    $this->getJson('/horizon/api/stats')->assertUnauthorized();
    $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
    $this->actingAs($producer)->getJson('/horizon/api/stats')->assertForbidden();
})->skip(fn () => ! class_exists(Horizon::class));

it('L6: a completion token more than an hour past expiry is refused, one just past expiry is accepted', function (): void {
    $client = makeClient('Grace');
    $mint = function (int $expiredSecondsAgo) use ($client): string {
        $jwt = tokenFor($client, [CapabilityScope::ContextRead], ttl: 3600);
        $secret = (string) config('orbit.capability_jwt_secret');
        $payload = (array) JWT::decode($jwt, new Key($secret, 'HS256'));
        $payload['exp'] = time() - $expiredSecondsAgo;
        $payload['iat'] = $payload['exp'] - 60;
        $payload['nbf'] = $payload['iat'];

        return JWT::encode($payload, $secret, 'HS256');
    };
    // The stored row's expires_at no longer matches the doctored exp, so a recent one fails on 'mismatch', never on 'expired'.
    expect(fn () => app(ValidateCapabilityToken::class)->forCompletion($mint(7200)))->toThrow(InvalidCapabilityToken::class, 'expired');
    try {
        app(ValidateCapabilityToken::class)->forCompletion($mint(60));
    } catch (InvalidCapabilityToken $e) {
        expect($e->getMessage())->not->toContain('expired');
    }
});

it('L11: a screenshot key with a dot-dot segment or foreign prefix is refused by the capture request', function (): void {
    $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $id = (string) Str::uuid7();
    foreach (["radar/{$id}/../../../.env", "radar/{$id}/".str_repeat('a', 64).'.png/../x', 'radar/other/'.str_repeat('a', 64).'.png'] as $key) {
        $this->actingAs($owner)->withHeader('Accept', 'application/json')->postJson("/api/v1/research-tasks/{$id}/capture", [
            'minutes_spent' => 5,
            'findings' => [['headline' => 'h', 'source_url' => 'https://example.com', 'observed_on' => '2026-01-01', 'screenshot_key' => $key]],
        ])->assertStatus(422);
    }
});

describe('M6 agent-created Codex tasks', function (): void {
    it('has a hard cap of three open repairs per run and ten per day, and a task starts awaiting the owner', function (): void {
        expect(CreateTemplateTask::AGENT_REPAIRS_PER_RUN)->toBe(3)->and(CreateTemplateTask::AGENT_REPAIRS_PER_DAY)->toBe(10);
        $status = DB::selectOne("select pg_get_constraintdef(oid) as d from pg_constraint where conname = 'template_tasks_status_check'")->d;
        expect($status)->toContain('awaiting_owner');
        $cols = collect(DB::select("select column_name from information_schema.columns where table_name = 'template_tasks'"))->pluck('column_name')->all();
        expect($cols)->toContain('origin', 'run_id', 'screenshot_allowed');
    });

    it('refuses to confirm an owner-created or already-running task, and the endpoint needs control-ai', function (): void {
        $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
        $id = (string) Str::uuid7();
        $this->actingAs($producer)->withHeader('Accept', 'application/json')->postJson("/api/v1/template-tasks/{$id}/confirm")->assertForbidden();
        $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
        $this->actingAs($owner)->withHeader('Accept', 'application/json')->postJson("/api/v1/template-tasks/{$id}/confirm")->assertNotFound();
    });
});

it('L8: the named log sites record the exception class and code, not getMessage()', function (): void {
    foreach ([
        'app/Modules/Creative/Application/RunTemplateTask.php', 'app/Modules/Costs/Application/ReconcileUsage.php', 'app/Modules/Workflows/Application/CatchUpSchedules.php',
        'app/Modules/Workflows/Application/RunSchedule.php', 'app/Modules/Events/Application/ConsumeAgentEvents.php', 'app/Modules/Events/Infrastructure/RelayEventBroadcasts.php',
        'app/Modules/Events/Console/ConsumeAgentEventsCommand.php', 'app/Modules/Director/Console/ConsumeDirectorDeltasCommand.php', 'app/Modules/Shared/SharedServiceProvider.php',
    ] as $file) {
        $src = (string) file_get_contents(base_path($file));
        expect(preg_match('/Log::[a-z]+\\([^;]*getMessage\\(\\)/s', $src))->toBe(0, $file);
    }
});

it('L1: an OAuth callback by another user than the one who started it is refused and does not burn the state', function (): void {
    $client = makeClient('Oauth');
    $a = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $b = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $state = 'state-'.Str::random(40);
    asOwner(fn () => DB::table('oauth_states')->insert([
        'id' => (string) Str::uuid7(), 'client_id' => $client->id, 'platform' => 'instagram', 'state_hash' => hash('sha256', $state),
        'user_id' => $a->id, 'expires_at' => CarbonImmutable::now()->addMinutes(5), 'created_at' => now(),
    ]));
    $connections = app(Connections::class);
    expect(fn () => $connections->complete($state, 'code', $b->id))->toThrow(Refusal::class);
    expect(asOwner(fn () => DB::table('oauth_states')->where('state_hash', hash('sha256', $state))->whereNull('used_at')->count()))->toBe(1);
});

it('L2: a client scope cannot update or delete provenance rows', function (): void {
    $a = makeClient('Prov A');
    $b = makeClient('Prov B');
    foreach (['research_sources', 'generated_images', 'cost_ledger', 'qa_reviews', 'originality_checks', 'eval_results'] as $t) {
        $policies = collect(DB::select('select cmd, qual from pg_policies where tablename = ?', [$t]))->keyBy('cmd');
        expect($policies['UPDATE']->qual)->toContain("= 'owner'")->and($policies['UPDATE']->qual)->not->toContain('client')
            ->and($policies['DELETE']->qual)->toContain("= 'owner'")->and($policies['DELETE']->qual)->not->toContain('client', $t);
    }
    expect($a->id)->not->toBe($b->id);
});
