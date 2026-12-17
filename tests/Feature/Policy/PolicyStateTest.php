<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\Queue;

/*
 * GET /internal/v1/policy/state (docs/API-CONTRACTS.md section C.1) for the agent's policy gate,
 * and the owner's per-client pause.
 */

beforeEach(function (): void {
    $this->client = makeClient('Policy Client');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
});

function psState(string $jwt): array
{
    return test()->flushHeaders()->withToken($jwt)->getJson('/internal/v1/policy/state')->assertOk()->json('data');
}

it('returns the pause flags and the configured web domains for the token', function (): void {
    $token = tokenFor($this->client, [CapabilityScope::ContextRead]);
    expect(psState($token))->toBe([
        'ai_paused' => false,
        'client_paused' => false,
        'web_domains' => ['gov.krd', 'kurdistan24.net', 'rudaw.net', '964media.com', 'shafaq.com'],
    ]);

    asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));
    expect(psState($token)['ai_paused'])->toBeTrue()
        ->and(psState(tokenFor(null, [CapabilityScope::ContextRead], 'director'))['client_paused'])->toBeFalse();
});

it('needs a capability token with context:read', function (): void {
    test()->getJson('/internal/v1/policy/state')->assertUnauthorized();
    test()->flushHeaders()->withToken(tokenFor($this->client, [CapabilityScope::GraphRead]))->getJson('/internal/v1/policy/state')->assertForbidden()->assertJsonPath('error.code', 'scope');
});

it('pauses and resumes one client for control-ai holders, with an event, idempotently', function (): void {
    $token = tokenFor($this->client, [CapabilityScope::ContextRead]);
    $other = makeClient('Unpaused');
    test()->actingAs($this->owner)->postJson("/api/v1/clients/{$this->client->id}/pause", [], ['Idempotency-Key' => 'p1'])
        ->assertOk()->assertJsonPath('data', ['client_id' => $this->client->id, 'ai_paused' => true, 'changed' => true]);
    test()->actingAs($this->owner)->postJson("/api/v1/clients/{$this->client->id}/pause", [], ['Idempotency-Key' => 'p2'])->assertJsonPath('data.changed', false);

    expect(psState($token)['client_paused'])->toBeTrue()
        ->and(psState(tokenFor($other, [CapabilityScope::ContextRead]))['client_paused'])->toBeFalse()
        ->and(asOwner(fn () => Client::query()->findOrFail($this->client->id)->ai_paused_by))->toBe($this->owner->id);
    $event = asOwner(fn () => Event::query()->where('type', 'client.ai_paused')->sole());
    expect([$event->actor, $event->client_id, $event->payload['paused']])->toBe(["user:{$this->owner->id}", $this->client->id, true]);

    test()->actingAs($this->owner)->postJson("/api/v1/clients/{$this->client->id}/resume", [], ['Idempotency-Key' => 'r1'])->assertJsonPath('data.changed', true);
    expect(psState($token)['client_paused'])->toBeFalse()
        ->and(asOwner(fn () => Event::query()->where('type', 'client.ai_resumed')->count()))->toBe(1);
});

it('refuses the client pause to roles without control-ai and without a key', function (): void {
    $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
    test()->actingAs($producer)->postJson("/api/v1/clients/{$this->client->id}/pause", [], ['Idempotency-Key' => 'p'])->assertForbidden();
    test()->actingAs($this->owner)->postJson("/api/v1/clients/{$this->client->id}/pause")->assertStatus(422);
    test()->actingAs($this->owner)->postJson('/api/v1/clients/01a19cc6-0000-7000-8000-000000000000/pause', [], ['Idempotency-Key' => 'p'])->assertNotFound();
});

it('starts no queued step of a paused client', function (): void {
    Queue::fake();
    fakeAgent();
    app(LoadWorkflowDefinitions::class)->handle();
    $run = app(StartWorkflowRun::class)->handle('occasion_brief', $this->client, ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], 'paused-run', 'system');
    test()->actingAs($this->owner)->postJson("/api/v1/clients/{$this->client->id}/pause", [], ['Idempotency-Key' => 'p'])->assertOk();

    expect(app(StartReadySteps::class)->handle()['started'])->toBe([])
        ->and(asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', 'discover')->sole()->status))->toBe('queued');
    test()->actingAs($this->owner)->postJson("/api/v1/clients/{$this->client->id}/resume", [], ['Idempotency-Key' => 'r'])->assertOk();
    expect(app(StartReadySteps::class)->handle()['started'])->toHaveCount(1);
});

it('answers the readiness probe with the service token alone, at agency level', function (): void {
    asOwner(fn () => Client::query()->whereKey($this->client->id)->update(['ai_paused_at' => now()]));
    $data = test()->flushHeaders()->withToken((string) config('orbit.service_token'))->getJson('/internal/v1/policy/state')->assertOk()->json('data');
    expect($data)->toBe(['ai_paused' => false, 'client_paused' => false, 'web_domains' => ['gov.krd', 'kurdistan24.net', 'rudaw.net', '964media.com', 'shafaq.com']]);
    test()->flushHeaders()->withToken('not-the-service-token')->getJson('/internal/v1/policy/state')->assertUnauthorized();
});
