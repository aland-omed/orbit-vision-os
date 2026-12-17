<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Integrations\Infrastructure\PlatformApp;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->client = makeClient('Integrations client');
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
    config(['integrations.apps.meta' => ['client_id' => null, 'client_secret' => null]]);
});

function withMetaCredentials(): void
{
    config(['integrations.apps.meta' => ['client_id' => 'app-123', 'client_secret' => 'secret-xyz']]);
}

function recordMeta(string $status): void
{
    test()->putJson('/api/v1/integrations/apps/meta', ['app_id' => $status === 'not_created' ? null : 'app-123', 'review_status' => $status])->assertOk();
}

describe('mode', function (): void {
    it('shows every platform in labelled test mode with the real reason when no app exists', function (): void {
        $res = $this->getJson("/api/v1/integrations?client={$this->client->id}")->assertOk();
        $platforms = collect($res->json('data.platforms'));
        expect($platforms)->toHaveCount(6)
            ->and($platforms->pluck('mode')->unique()->all())->toBe(['test'])
            ->and($platforms->pluck('reason')->unique()->all())->toBe(['no_app'])
            ->and($platforms->firstWhere('platform', 'instagram')['quota']['limit'])->toBe(100);
    });

    it('stays in test mode until the app is approved and has credentials, in that order of reasons', function (): void {
        recordMeta('in_review');
        $mode = fn () => collect($this->getJson('/api/v1/integrations')->json('data.platforms'))->firstWhere('platform', 'facebook_page');
        expect($mode()['reason'])->toBe('app_not_approved');
        recordMeta('approved');
        expect($mode()['reason'])->toBe('no_credentials')->and($mode()['mode'])->toBe('test');
        withMetaCredentials();
        expect($mode()['mode'])->toBe('live');
    });

    it('never lets a labelled test account become live, even with an approved app', function (): void {
        recordMeta('approved');
        withMetaCredentials();
        $res = $this->withHeader('Idempotency-Key', 'test-acct-'.Str::uuid7())->postJson("/api/v1/clients/{$this->client->id}/integrations/instagram/test-account", ['display_name' => 'Demo IG'])->assertCreated();
        $overview = collect($this->getJson("/api/v1/integrations?client={$this->client->id}")->json('data.platforms'))->firstWhere('platform', 'instagram');
        expect($overview['accounts'][0]['mode'])->toBe('test')->and($overview['accounts'][0]['reason'])->toBe('test_account')
            ->and($res->json('data.account.test_mode'))->toBeTrue();
        expect(fn () => asOwner(fn () => ConnectedAccount::query()->where('id', $res->json('data.account.id'))->update(['token_ciphertext' => 'x'])))->toThrow(QueryException::class);
    });

    it('requires manage-integrations: a non-owner is refused', function (): void {
        $editor = asOwner(fn () => User::factory()->role(Role::Editor)->create());
        $this->actingAs($editor)->getJson('/api/v1/integrations')->assertForbidden();
    });
});

describe('oauth', function (): void {
    it('answers 409 test_mode and creates nothing when no credentials exist', function (): void {
        $this->postJson("/api/v1/clients/{$this->client->id}/integrations/instagram/connect")->assertStatus(409)
            ->assertJsonPath('error.code', 'test_mode')->assertJsonPath('error.details.reason', 'no_credentials');
        expect(asOwner(fn () => DB::table('oauth_states')->count()))->toBe(0);
    });

    it('round-trips with recorded Meta responses, stores tokens encrypted and never returns or logs them', function (): void {
        withMetaCredentials();
        Log::spy();
        $url = $this->postJson("/api/v1/clients/{$this->client->id}/integrations/instagram/connect")->assertOk()->json('data.authorize_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        expect($url)->toStartWith('https://www.facebook.com/')->and($q['client_id'])->toBe('app-123')->and($q['scope'])->toContain('instagram_content_publish');
        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::sequence()
                ->push(['access_token' => 'SHORT-TOKEN', 'token_type' => 'bearer'])
                ->push(['access_token' => 'LONG-TOKEN', 'expires_in' => 5183944]),
            'graph.facebook.com/*/me/accounts*' => Http::response(['data' => [
                ['id' => 'page-1', 'name' => 'No IG page', 'access_token' => 'PAGE-A'],
                ['id' => 'page-2', 'name' => 'Studio', 'access_token' => 'PAGE-TOKEN-SECRET', 'instagram_business_account' => ['id' => 'ig-77', 'username' => 'studio_ig']],
            ]]),
        ]);
        $this->getJson('/api/v1/integrations/oauth/callback?state='.$q['state'].'&code=auth-code')->assertRedirect('/integrations?connected=instagram');
        $row = asOwner(fn () => ConnectedAccount::query()->sole());
        expect($row->external_id)->toBe('ig-77')->and($row->display_name)->toBe('studio_ig')->and($row->test_mode)->toBeFalse()
            ->and($row->token_ciphertext)->not->toContain('PAGE-TOKEN-SECRET')
            ->and(Crypt::decryptString((string) $row->token_ciphertext))->toBe('PAGE-TOKEN-SECRET')
            ->and($row->toArray())->not->toHaveKey('token_ciphertext');
        $body = $this->getJson("/api/v1/integrations?client={$this->client->id}")->getContent();
        expect($body)->not->toContain('PAGE-TOKEN-SECRET')->not->toContain('ciphertext')->not->toContain('secret-xyz');
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('error');
        // Not approved yet: connected, but still test mode with the real reason.
        $acc = collect(json_decode($body, true)['data']['platforms'])->firstWhere('platform', 'instagram')['accounts'][0];
        expect($acc['mode'])->toBe('test')->and($acc['reason'])->toBe('no_app');
    });

    it('refuses an unknown, replayed or expired state', function (): void {
        withMetaCredentials();
        $this->getJson('/api/v1/integrations/oauth/callback?state=nope&code=c')->assertStatus(422)->assertJsonPath('error.code', 'invalid_state');
        $url = $this->postJson("/api/v1/clients/{$this->client->id}/integrations/facebook_page/connect")->json('data.authorize_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        Http::fake(['graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'T', 'expires_in' => 10]), 'graph.facebook.com/*/me/accounts*' => Http::response(['data' => [['id' => 'p', 'name' => 'P', 'access_token' => 'PT']]])]);
        $this->getJson('/api/v1/integrations/oauth/callback?state='.$q['state'].'&code=c')->assertRedirect();
        $this->getJson('/api/v1/integrations/oauth/callback?state='.$q['state'].'&code=c')->assertStatus(422);
        $this->travel(11)->minutes();
        $url = $this->postJson("/api/v1/clients/{$this->client->id}/integrations/facebook_page/connect")->json('data.authorize_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q2);
        $this->travel(11)->minutes();
        $this->getJson('/api/v1/integrations/oauth/callback?state='.$q2['state'].'&code=c')->assertStatus(422);
    });

    it('reports a platform rejection without leaking the request', function (): void {
        withMetaCredentials();
        $url = $this->postJson("/api/v1/clients/{$this->client->id}/integrations/instagram/connect")->json('data.authorize_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'bad code']], 400)]);
        $res = $this->getJson('/api/v1/integrations/oauth/callback?state='.$q['state'].'&code=bad')->assertStatus(502);
        expect($res->getContent())->not->toContain('secret-xyz')->and(asOwner(fn () => ConnectedAccount::query()->count()))->toBe(0);
    });

    it('disconnects by clearing the tokens', function (): void {
        $acc = asOwner(fn () => ConnectedAccount::query()->create([
            'client_id' => $this->client->id, 'platform' => 'youtube', 'display_name' => 'Chan', 'test_mode' => false,
            'token_ciphertext' => Crypt::encryptString('t'), 'status' => 'connected', 'scopes' => [],
        ]));
        $this->postJson("/api/v1/clients/{$this->client->id}/integrations/accounts/{$acc->id}/disconnect")->assertOk()->assertJsonPath('data.account.status', 'disconnected');
        expect(asOwner(fn () => ConnectedAccount::query()->findOrFail($acc->id)->token_ciphertext))->toBeNull();
    });
});

describe('isolation and records', function (): void {
    it('keeps accounts inside their client by row-level security', function (): void {
        $other = makeClient('Other');
        asOwner(fn () => ConnectedAccount::query()->create(['client_id' => $other->id, 'platform' => 'tiktok', 'display_name' => 'x', 'test_mode' => true, 'status' => 'connected', 'scopes' => []]));
        app(DatabaseScope::class)->runAsClient(ClientId::fromString($this->client->id), function (): void {
            expect(ConnectedAccount::query()->count())->toBe(0);
            expect(fn () => ConnectedAccount::query()->create(['client_id' => Client::query()->first()?->id ?? Str::uuid7()->toString(), 'platform' => 'tiktok', 'display_name' => 'y', 'test_mode' => true, 'status' => 'connected', 'scopes' => []]))->not->toThrow(Throwable::class);
        });
    });

    it('records the real app review state and returns it on the cards', function (): void {
        $this->putJson('/api/v1/integrations/apps/tiktok', ['app_id' => 'ck-1', 'review_status' => 'in_review', 'audit_passed' => false])->assertOk();
        $this->putJson('/api/v1/integrations/apps/bogus', ['app_id' => null, 'review_status' => 'approved'])->assertNotFound();
        $this->putJson('/api/v1/integrations/apps/tiktok', ['app_id' => null, 'review_status' => 'maybe'])->assertStatus(422);
        $card = collect($this->getJson('/api/v1/integrations')->json('data.platforms'))->firstWhere('platform', 'tiktok');
        expect($card['review_status'])->toBe('in_review')->and($card['app_id'])->toBe('ck-1')->and(asOwner(fn () => PlatformApp::query()->count()))->toBe(1);
    });
});
