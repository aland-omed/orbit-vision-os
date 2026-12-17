<?php

declare(strict_types=1);

use App\Modules\Director\Domain\DirectorAgent;
use App\Modules\Director\Domain\DirectorBroadcaster;
use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeDirectorAgent;
use Tests\Support\FakeDirectorBroadcaster;

/** Shared helpers for the Director tests (p1.director). */
function directorFakes(): array
{
    $agent = new FakeDirectorAgent;
    $broadcaster = new FakeDirectorBroadcaster;
    app()->instance(DirectorAgent::class, $agent);
    app()->instance(DirectorBroadcaster::class, $broadcaster);

    return [$agent, $broadcaster];
}

function directorUser(Role $role = Role::Owner): User
{
    return asOwner(fn () => User::factory()->role($role)->create());
}

function directorTurn(User $user, string $text = 'What is everyone working on?', string $key = 'turn-1', array $attachments = []): TestResponse
{
    return test()->actingAs($user)->postJson('/api/v1/director/turns', ['text' => $text, 'attachments' => $attachments], ['Idempotency-Key' => $key]);
}

/** A turn row read under its user's own scope (RLS on user_id). */
function directorTurnRow(User $user, string $turnId): DirectorTurn
{
    return app(DatabaseScope::class)->runAsUser($user->id, fn () => DirectorTurn::query()->findOrFail($turnId));
}

/** The capability JWT the Director turn was started with (sent to the fake agent service). */
function directorJwt(FakeDirectorAgent $agent, string $turnId): string
{
    foreach (array_reverse($agent->starts) as $start) {
        if ($start['payload']->turnId === $turnId) {
            return $start['payload']->capabilityToken;
        }
    }
    throw new RuntimeException("No start for turn {$turnId}.");
}

/** @param list<string> $args */
function directorRedis(array $args): mixed
{
    return Redis::connection('streams')->client()->executeRaw($args);
}
