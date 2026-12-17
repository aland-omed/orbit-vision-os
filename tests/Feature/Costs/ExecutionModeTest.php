<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Application\BillableExecutionPolicy;
use Illuminate\Support\Facades\Http;

it('blocks API use in subscription-only mode even when billing was previously enabled', function (): void {
    config(['orbit.execution_mode' => 'subscription_only', 'orbit.billing.providers.anthropic' => true]);
    Http::preventStrayRequests();
    $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->actingAs($owner)->getJson('/api/v1/execution')->assertOk()
        ->assertJsonPath('data.mode', 'subscription_only')->assertJsonPath('data.ready', false)
        ->assertJsonPath('data.authentication', 'unverified')->assertJsonPath('data.separately_billable', false);
    expect(fn () => app(BillableExecutionPolicy::class)->assertEnabled('anthropic'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('keeps execution configuration owner-only', function (): void {
    $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
    $this->actingAs($producer)->getJson('/api/v1/execution')->assertForbidden();
});

it('enables native Claude and Codex only with explicit opt-in and matching authenticated health', function (): void {
    config(['orbit.execution_mode' => 'subscription_only', 'orbit.native_subscriptions_enabled' => true,
        'orbit.billing.providers.anthropic' => false, 'orbit.billing.providers.openai' => false]);
    $policy = app(BillableExecutionPolicy::class);
    $policy->assertEnabled('anthropic');
    $policy->assertEnabled('codex');
    expect(fn () => $policy->assertEnabled('openai'))->toThrow(InvalidArgumentException::class);
    $agentMode = 'subscription_only';
    Http::fake(function () use (&$agentMode) {
        return Http::response(['execution' => ['mode' => $agentMode, 'ready' => true, 'authentication' => $agentMode === 'subscription_only' ? 'native_subscription' : 'api_key_configured']]);
    });
    $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->actingAs($owner)->getJson('/api/v1/execution')->assertOk()
        ->assertJsonPath('data.ready', true)->assertJsonPath('data.authentication', 'native_subscription')
        ->assertJsonPath('data.separately_billable', false)->assertJsonPath('data.subscription_limits', null);
    $agentMode = 'api';
    $this->getJson('/api/v1/execution')->assertOk()->assertJsonPath('data.ready', false);
});

it('prevents a non-owner from using the native subscription through the Director', function (): void {
    config(['orbit.execution_mode' => 'subscription_only', 'orbit.native_subscriptions_enabled' => true]);
    $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
    $this->actingAs($producer)->postJson('/api/v1/director/turns', ['text' => 'Hello'], ['Idempotency-Key' => 'native-owner-only'])->assertForbidden();
});

it('requires agreeing modes and billing opt-in before reporting API readiness', function (): void {
    config(['orbit.execution_mode' => 'api', 'orbit.billing.providers.anthropic' => true]);
    $agentMode = 'subscription_only';
    Http::fake(function () use (&$agentMode) {
        return Http::response(['execution' => ['mode' => $agentMode, 'ready' => true]]);
    });
    $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->actingAs($owner)->getJson('/api/v1/execution')->assertOk()->assertJsonPath('data.ready', false);
    $agentMode = 'api';
    $this->getJson('/api/v1/execution')->assertOk()->assertJsonPath('data.ready', true)->assertJsonPath('data.separately_billable', true);
});
