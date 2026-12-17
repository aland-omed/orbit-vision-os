<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\AgentService\AgentService;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\DatabaseTestCase;
use Tests\Support\FakeAgentService;
use Tests\TestCase;

pest()->extend(DatabaseTestCase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');

/**
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function asOwner(Closure $callback): mixed
{
    return app(DatabaseScope::class)->runAsOwner($callback);
}

function makeClient(string $name): Client
{
    return asOwner(fn () => Client::factory()->create(['name' => $name]));
}

function makeRun(Client $client): WorkflowRun
{
    return asOwner(fn () => WorkflowRun::query()->create([
        'client_id' => $client->id,
        'definition_key' => 'w2_research',
        'status' => 'running',
        'budget_usd' => '1.0000',
        'idempotency_key' => (string) Str::uuid7(),
    ]));
}

/** @param list<CapabilityScope> $scopes */
function tokenFor(?Client $client, array $scopes = [CapabilityScope::GraphRead], string $role = 'researcher', ?int $ttl = null): string
{
    return app(IssueCapabilityToken::class)->handle(
        clientId: $client === null ? null : ClientId::fromString($client->id),
        roleKey: $role,
        scopes: $scopes,
        ttlSeconds: $ttl,
    );
}

/** A second connection to the test database, outside the test transaction (concurrency tests). */
function secondConnection(): Connection
{
    config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);

    return DB::connection('pgsql_second');
}

/** A shared contract fixture from contracts/fixtures (also read by the Zod tests). */
function contractFixture(string $name): array
{
    return json_decode((string) file_get_contents(base_path("contracts/fixtures/{$name}.json")), true);
}

/** Binds a fresh FakeAgentService as the agent service for this test. */
function fakeAgent(): FakeAgentService
{
    $fake = new FakeAgentService;
    app()->instance(AgentService::class, $fake);

    return $fake;
}
