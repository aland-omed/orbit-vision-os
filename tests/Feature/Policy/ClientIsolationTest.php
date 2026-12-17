<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->a = makeClient('Client A');
    $this->b = makeClient('Client B');
    $this->runA = makeRun($this->a);
    $this->runB = makeRun($this->b);
    $this->token = tokenFor($this->a);
});

it('lists only the token client', function (): void {
    $this->withToken($this->token)->getJson('/internal/v1/clients')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->a->id);
});

it('returns 404 for another client by id', function (): void {
    $this->withToken($this->token)->getJson("/internal/v1/clients/{$this->b->id}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'not_found');
});

it('denies a runs filter naming another client with client_isolation', function (): void {
    $this->withToken($this->token)->getJson("/internal/v1/runs?client_id={$this->b->id}")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'client_isolation');
    $this->withToken($this->token)->getJson('/internal/v1/runs?client_id='.strtoupper($this->a->id))
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->withToken($this->token)->getJson('/internal/v1/runs')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->runA->id);
});

it('returns 404 for another client run', function (): void {
    $this->withToken($this->token)->getJson("/internal/v1/runs/{$this->runB->id}")->assertNotFound();
    $this->withToken($this->token)->getJson("/internal/v1/runs/{$this->runA->id}")->assertOk();
});

it('hides other clients from a crafted raw query even without Eloquent scopes', function (): void {
    $scope = app(DatabaseScope::class);
    $scope->runAsClient(ClientId::fromString($this->a->id), function (): void {
        expect(DB::select('select id from clients where id = ?', [$this->b->id]))->toBe([])
            ->and(DB::select('select id from workflow_runs where client_id = ?', [$this->b->id]))->toBe([])
            ->and(DB::select('select id from workflow_runs where client_id = ? or 1 = 1', [$this->b->id]))->toHaveCount(1)
            ->and(Client::withoutGlobalScopes()->find($this->b->id))->toBeNull()
            ->and(WorkflowRun::withoutGlobalScopes()->count())->toBe(1);
    });
});

it('rejects writing a row for another client under a client scope', function (): void {
    $scope = app(DatabaseScope::class);
    expect(fn () => $scope->runAsClient(ClientId::fromString($this->a->id), fn () => DB::transaction(fn () => WorkflowRun::query()->create([
        'client_id' => $this->b->id,
        'definition_key' => 'w2_research',
        'status' => 'running',
        'budget_usd' => '1',
        'idempotency_key' => (string) Str::uuid7(),
    ]))))->toThrow(QueryException::class, 'row-level security');
});

it('rejects updating another client run under a client scope', function (): void {
    $scope = app(DatabaseScope::class);
    $affected = $scope->runAsClient(ClientId::fromString($this->a->id), fn () => DB::update(
        "update workflow_runs set status = 'cancelled' where id = ?", [$this->runB->id],
    ));
    expect($affected)->toBe(0)
        ->and(asOwner(fn () => WorkflowRun::query()->find($this->runB->id)?->status))->toBe('running');
});

it('returns the envelope 404 for a non-UUID id', function (): void {
    $this->withToken($this->token)->getJson('/internal/v1/runs/abc')->assertNotFound()->assertJsonPath('error.code', 'not_found');
    $this->withToken($this->token)->getJson('/internal/v1/clients/abc')->assertNotFound()->assertJsonPath('error.code', 'not_found');
});

it('lets the Director all-clients token read every client, and its scope write nothing', function (): void {
    $this->withToken(tokenFor(null, role: 'director'))->getJson('/internal/v1/clients')
        ->assertOk()->assertJsonCount(2, 'data');

    $scope = app(DatabaseScope::class);
    expect(fn () => $scope->runAsAllClientsRead(fn () => DB::transaction(fn () => WorkflowRun::query()->create([
        'client_id' => $this->a->id,
        'definition_key' => 'w2_research',
        'status' => 'running',
        'budget_usd' => '1',
        'idempotency_key' => (string) Str::uuid7(),
    ]))))->toThrow(QueryException::class, 'row-level security');
});

it('leaves no scope behind after an internal request', function (): void {
    $this->withToken($this->token)->getJson('/internal/v1/clients')->assertOk();

    expect(DB::select('select id from clients'))->toBe([])
        ->and(DB::selectOne("select coalesce(current_setting('app.client_id', true), '') as c")->c)->toBe('');
});
