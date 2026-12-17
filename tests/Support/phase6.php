<?php

declare(strict_types=1);

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Approvals\Infrastructure\ExternalApproval;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Integrations\Domain\Platform;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Integrations\Infrastructure\PlatformApp;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/roles_v0.php';

/*
 * Shared helpers for the Phase 6 tests (Integrations, Publishing, Metrics, Ads, Reports).
 * Everything here writes rows directly under owner scope; no platform is ever called.
 */

/** An approved `graphic` (or other kind) artifact of the client, behind its own run and approval row. */
function p6Artifact(Client $client, User $owner, string $key, string $kind = 'graphic', string $status = 'approved'): string
{
    rvLoad(false);
    $run = rvRun($client, $key);
    $step = asOwner(fn () => RunStep::query()->where('run_id', $run->id)->orderBy('created_at')->firstOrFail());
    $content = ['title' => 'Approved content '.$key];

    return asOwner(function () use ($client, $owner, $run, $step, $content, $kind, $status): string {
        $approval = Approval::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $client->id, 'run_id' => $run->id, 'step_id' => $step->id, 'step_key' => $step->key, 'subject_type' => 'step_output', 'subject_id' => $step->id,
            'kind' => $kind, 'round' => 0, 'status' => 'approved', 'decided_by' => $owner->id, 'decided_at' => now()]);
        $id = (string) Str::uuid7();
        DB::table('artifacts')->insert(['id' => $id, 'client_id' => $client->id, 'run_id' => $run->id, 'step_id' => $step->id, 'role_key' => 'designer', 'kind' => $kind, 'title' => 'Approved '.$kind, 'status' => $status,
            'content' => json_encode($content), 'content_hash' => hash('sha256', json_encode($content)), 'version' => 1, 'lineage_id' => (string) Str::uuid7(), 'approval_id' => $approval->id, 'decided_at' => now(),
            'idempotency_key' => substr(hash('sha256', $id), 0, 64), 'request_hash' => hash('sha256', $id), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    });
}

/**
 * A publication row written directly. `published` is a live, really-published row (platform id and time set);
 * `test_recorded` is a test-mode row. Used by the metrics, reports and ads tests that need posts to exist.
 */
function p6Publication(Client $client, User $owner, ConnectedAccount $account, string $status = 'published', string $format = 'image', ?CarbonImmutable $publishedAt = null): Publication
{
    static $n = 0;
    $n++;
    $artifact = p6Artifact($client, $owner, 'p6pub-'.$n.'-'.Str::random(6));
    $live = $status === 'published';
    $id = (string) Str::uuid7();
    $approval = asOwner(fn () => ExternalApproval::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $client->id, 'kind' => 'publish', 'subject_type' => 'publication', 'subject_id' => $id,
        'status' => 'approved', 'requested_by' => $owner->id, 'decided_by' => $owner->id, 'decided_at' => now()]));

    return asOwner(fn () => Publication::query()->create([
        'id' => $id, 'client_id' => $client->id, 'artifact_id' => $artifact, 'account_id' => $account->id, 'platform' => $account->platform, 'format' => $format, 'caption' => 'Post '.$n,
        'media' => [['url' => 'https://cdn.example/'.$n.'.jpg', 'kind' => 'image']], 'scheduled_for' => ($publishedAt ?? CarbonImmutable::now()->subDay()), 'status' => $status,
        'policy_id' => null, 'approval_id' => $approval->id, 'idempotency_key' => hash('sha256', $artifact.':'.$account->platform), 'created_by' => 'test',
        'mode' => $live ? 'live' : 'test', 'external_post_id' => $live ? 'ext-'.$n : null, 'published_at' => $live ? ($publishedAt ?? CarbonImmutable::now()->subDay()) : null,
        'would_send' => $live ? null : [['step' => 'publish', 'method' => 'POST', 'url' => 'https://example/', 'body' => []]],
    ]));
}

/** A connected account. `live` gives it a token and an approved app with credentials; otherwise a labelled test account. */
function p6Account(Client $client, string $platform, bool $live = false, string $externalId = 'acct-1'): ConnectedAccount
{
    return asOwner(function () use ($client, $platform, $live, $externalId): ConnectedAccount {
        if ($live) {
            $appKey = Platform::from($platform)->appKey();
            PlatformApp::query()->firstOrCreate(['app_key' => $appKey], ['app_id' => 'app-1', 'review_status' => 'approved', 'audit_passed' => false]);
            config(["integrations.apps.{$appKey}" => ['client_id' => 'cid', 'client_secret' => 'csecret']]);
        }

        return ConnectedAccount::query()->create([
            'client_id' => $client->id, 'platform' => $platform, 'external_id' => $externalId, 'display_name' => $live ? 'Live account' : 'Test account',
            'test_mode' => ! $live, 'status' => 'connected', 'scopes' => [], 'token_ciphertext' => $live ? Crypt::encryptString('TOKEN-'.$platform) : null,
        ]);
    });
}
