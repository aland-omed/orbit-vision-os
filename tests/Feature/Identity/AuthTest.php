<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;

beforeEach(function (): void {
    $this->user = asOwner(fn () => User::factory()->role(Role::Producer)->create(['email' => 'p@orbit.test', 'password' => 'correct-horse']));
});

it('logs in with a session and reports role and permissions', function (): void {
    $this->postJson('/api/v1/auth/login', ['email' => 'p@orbit.test', 'password' => 'correct-horse'])
        ->assertOk()
        ->assertJsonPath('data.role', 'producer')
        ->assertJsonPath('data.permissions', ['view-office', 'manage-clients', 'production-dashboards', 'upload-footage', 'view-costs']);

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.email', 'p@orbit.test');
});

it('rejects a wrong password without saying which field was wrong', function (): void {
    $this->postJson('/api/v1/auth/login', ['email' => 'p@orbit.test', 'password' => 'nope'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'invalid_credentials');
    $this->assertGuest();
});

it('throttles repeated failures', function (): void {
    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/auth/login', ['email' => 'p@orbit.test', 'password' => 'nope']);
    }
    $this->postJson('/api/v1/auth/login', ['email' => 'p@orbit.test', 'password' => 'correct-horse'])->assertStatus(429);
});

it('returns JSON 401 for guests on the public API', function (): void {
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->getJson('/api/v1/clients')->assertUnauthorized();
});

it('logs out', function (): void {
    $this->actingAs($this->user)->postJson('/api/v1/auth/logout')->assertOk();
    $this->assertGuest('web');
});

it('uses the API envelope for auth, authorization and validation errors', function (): void {
    $this->getJson('/api/v1/clients')->assertUnauthorized()->assertExactJson([
        'ok' => false, 'data' => null, 'error' => ['code' => 'unauthenticated', 'message' => 'Sign in required.'],
    ]);
    $this->actingAs(asOwner(fn () => User::factory()->role(Role::Editor)->create()))
        ->getJson('/api/v1/clients')->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    $this->postJson('/api/v1/auth/login', ['email' => 'not-an-email'])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_input')->assertJsonStructure(['error' => ['fields' => ['email', 'password']]]);
});

it('uses the envelope for other HTTP errors on the API', function (): void {
    $this->deleteJson('/api/v1/auth/login')->assertStatus(405)->assertJsonPath('error.code', 'method_not_allowed');
    $this->getJson('/internal/v1/nope')->assertNotFound()->assertJsonPath('error.code', 'not_found');
});
