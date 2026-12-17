<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\ClientMember;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;

beforeEach(function (): void {
    $this->a = makeClient('Client A');
    $this->b = makeClient('Client B');
});

function userWithRole(Role $role): User
{
    return asOwner(fn () => User::factory()->role($role)->create());
}

it('lets owner and producer see every client', function (Role $role): void {
    $this->actingAs(userWithRole($role))->getJson('/api/v1/clients')->assertOk()->assertJsonCount(2, 'data');
})->with([Role::Owner, Role::Producer]);

it('limits a client viewer to their own client', function (): void {
    $viewer = userWithRole(Role::ClientViewer);
    asOwner(fn () => ClientMember::query()->create(['client_id' => $this->a->id, 'user_id' => $viewer->id, 'can_approve' => true]));

    $this->actingAs($viewer)->getJson('/api/v1/clients')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->a->id);
    $this->actingAs($viewer)->getJson("/api/v1/clients/{$this->a->id}")->assertOk();
    $this->actingAs($viewer)->getJson("/api/v1/clients/{$this->b->id}")->assertNotFound();
});

it('gives a client viewer without membership nothing', function (): void {
    $this->actingAs(userWithRole(Role::ClientViewer))->getJson('/api/v1/clients')->assertOk()->assertJsonCount(0, 'data');
});

it('forbids videographers and editors from the client list', function (Role $role): void {
    $this->actingAs(userWithRole($role))->getJson('/api/v1/clients')->assertForbidden();
})->with([Role::Videographer, Role::Editor]);
