<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\Contract;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-03-10 09:00:00');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->client = makeClient('Contract client');
    $this->base = "/api/v1/clients/{$this->client->id}";
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
    $contract = cpost("{$this->base}/contracts", ['title' => 'Retainer', 'starts_on' => '2026-01-01', 'period_unit' => 'month', 'status' => 'active', 'value' => ['amount' => '1500.00', 'currency' => 'USD']])->assertCreated()->json('data.contract');
    $this->contract = $contract['id'];
    $this->reel = cpost("{$this->base}/contracts/{$this->contract}/deliverables", ['kind' => 'reel', 'quantity_per_period' => 4])->assertCreated()->json('data.deliverable.id');
});

afterEach(fn () => CarbonImmutable::setTestNow());

function cpost(string $url, array $data, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? 'ct:'.Str::uuid7())->postJson($url, $data);
}

function entry(string $type, int $quantity, string $on, ?string $key = null, string $reason = 'Recorded by the owner'): TestResponse
{
    return cpost(test()->base.'/contracts/'.test()->contract.'/ledger', ['deliverable_id' => test()->reel, 'on' => $on, 'entry_type' => $type, 'quantity' => $quantity, 'reason' => $reason], $key);
}

function periodRow(int $index): array
{
    return test()->getJson(test()->base.'/contracts/'.test()->contract.'/rollup')->assertOk()->json("data.periods.{$index}.deliverables.0");
}

it('stores contract value as an exact Money object and rejects fractions of a minor unit', function (): void {
    $contracts = $this->getJson("{$this->base}/contracts")->assertOk()->json('data.contracts');
    expect($contracts[0]['value'])->toBe(['amount' => '1500.00', 'currency' => 'USD', 'minor' => 150000])->and($contracts[0]['deliverables'])->toHaveCount(1);
    cpost("{$this->base}/contracts", ['title' => 'X', 'starts_on' => '2026-01-01', 'period_unit' => 'month', 'value' => ['amount' => '10.001', 'currency' => 'USD']])->assertUnprocessable();
    cpost("{$this->base}/contracts", ['title' => 'X', 'starts_on' => '2026-01-01', 'period_unit' => 'month', 'value' => ['amount' => '10', 'currency' => 'GBP']])->assertUnprocessable();
    cpost("{$this->base}/contracts/{$this->contract}/deliverables", ['kind' => 'reel', 'quantity_per_period' => 2])->assertUnprocessable();
});

it('rolls up owed delivered remaining and overdelivered per period', function (): void {
    entry('delivered', 3, '2026-01-15')->assertCreated();
    entry('approved', 2, '2026-01-20')->assertCreated();
    entry('delivered', 6, '2026-03-02')->assertCreated();
    $rollup = $this->getJson("{$this->base}/contracts/{$this->contract}/rollup")->assertOk()->assertJsonPath('data.as_of', '2026-03-10')->assertJsonCount(3, 'data.periods')->json('data.periods');
    expect($rollup[0]['deliverables'][0])->toMatchArray(['owed' => 4, 'delivered' => 3, 'approved' => 2, 'remaining' => 1, 'overdelivered' => 0])
        ->and($rollup[1]['deliverables'][0])->toMatchArray(['owed' => 4, 'delivered' => 0, 'remaining' => 4])
        ->and($rollup[2]['deliverables'][0])->toMatchArray(['owed' => 4, 'delivered' => 6, 'remaining' => 0, 'overdelivered' => 2])
        ->and($rollup[0]['period_start'])->toBe('2026-01-01')->and($rollup[0]['period_end'])->toBe('2026-02-01');
});

it('assigns entries on period boundaries to the right period', function (): void {
    entry('delivered', 1, '2026-01-31')->assertCreated()->assertJsonPath('data.entry.period_start', '2026-01-01');
    entry('delivered', 1, '2026-02-01')->assertCreated()->assertJsonPath('data.entry.period_start', '2026-02-01');
    entry('delivered', 1, '2026-02-28')->assertCreated()->assertJsonPath('data.entry.period_start', '2026-02-01');
    entry('delivered', 1, '2025-12-31')->assertUnprocessable();
    expect(periodRow(0)['delivered'])->toBe(1)->and(periodRow(1)['delivered'])->toBe(2);
});

it('refuses delivered entries dated in the future but allows planned work', function (): void {
    entry('delivered', 1, '2026-03-11')->assertUnprocessable();
    entry('planned', 2, '2026-03-25')->assertCreated();
    expect(periodRow(2)['planned'])->toBe(2);
});

it('carries units forward without double counting and caps carry-over at the previous remaining', function (): void {
    entry('delivered', 1, '2026-01-10')->assertCreated();
    entry('carried_over', 4, '2026-02-01')->assertUnprocessable();
    entry('carried_over', 3, '2026-02-01', reason: 'Client postponed shoots')->assertCreated();
    entry('carried_over', 1, '2026-01-05')->assertUnprocessable();
    $jan = periodRow(0);
    $feb = periodRow(1);
    expect($jan)->toMatchArray(['owed' => 4, 'delivered' => 1, 'carried_out' => 3, 'remaining' => 0])
        ->and($feb)->toMatchArray(['carried_in' => 3, 'owed' => 7, 'remaining' => 7]);
    entry('carried_over', 1, '2026-02-02')->assertUnprocessable();
    entry('carried_over', 1, '2026-01-02')->assertUnprocessable();
});

it('applies signed adjustments but never lets a period owe a negative amount', function (): void {
    entry('adjusted', -1, '2026-03-05', reason: 'Client paused one reel')->assertCreated();
    entry('adjusted', 2, '2026-03-06', reason: 'Extra campaign')->assertCreated();
    expect(periodRow(2))->toMatchArray(['adjusted' => 1, 'owed' => 5, 'remaining' => 5]);
    entry('adjusted', -6, '2026-03-07')->assertUnprocessable();
    entry('adjusted', 0, '2026-03-07')->assertUnprocessable();
    entry('delivered', -1, '2026-03-07')->assertUnprocessable();
    entry('delivered', 1, '2026-03-07', reason: '   ')->assertUnprocessable();
});

it('caps approved units at delivered units', function (): void {
    entry('delivered', 2, '2026-03-02')->assertCreated();
    entry('approved', 3, '2026-03-03')->assertUnprocessable();
    entry('approved', 2, '2026-03-03')->assertCreated();
    entry('approved', 1, '2026-03-04')->assertUnprocessable();
});

it('records a ledger entry once per idempotency key and conflicts on changed content', function (): void {
    $first = entry('delivered', 2, '2026-03-02', 'ledger-key-0001')->assertCreated()->json('data.entry.id');
    entry('delivered', 2, '2026-03-02', 'ledger-key-0001')->assertOk()->assertJsonPath('data.entry.id', $first);
    entry('delivered', 3, '2026-03-02', 'ledger-key-0001')->assertStatus(409);
    expect(asOwner(fn () => DB::table('deliverable_ledger')->count()))->toBe(1)->and(periodRow(2)['delivered'])->toBe(2);
    $this->withoutHeader('Idempotency-Key')->postJson("{$this->base}/contracts/{$this->contract}/ledger", ['deliverable_id' => $this->reel, 'on' => '2026-03-02', 'entry_type' => 'delivered', 'quantity' => 1, 'reason' => 'x'])->assertUnprocessable();
});

it('keeps the ledger append-only and quantities frozen once entries exist', function (): void {
    $id = entry('delivered', 1, '2026-03-02')->json('data.entry.id');
    expect(fn () => DB::transaction(fn () => DB::table('deliverable_ledger')->where('id', $id)->update(['quantity' => 9])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('deliverable_ledger')->where('id', $id)->delete()))->toThrow(QueryException::class);
    $this->withHeader('Idempotency-Key', 'qty-edit-0001')->patchJson("{$this->base}/contracts/{$this->contract}/deliverables/{$this->reel}", ['quantity_per_period' => 5])->assertStatus(409);
    $this->withHeader('Idempotency-Key', 'end-edit-0001')->patchJson("{$this->base}/contracts/{$this->contract}", ['ends_on' => '2026-02-15'])->assertStatus(409);
});

it('blocks entries on draft contracts and stops periods at ends_on', function (): void {
    $draft = cpost("{$this->base}/contracts", ['title' => 'Draft', 'starts_on' => '2026-01-01', 'period_unit' => 'month', 'ends_on' => '2026-02-10', 'value' => ['amount' => '1', 'currency' => 'IQD']])->json('data.contract.id');
    $d = cpost("{$this->base}/contracts/{$draft}/deliverables", ['kind' => 'post', 'quantity_per_period' => 2])->json('data.deliverable.id');
    $body = ['deliverable_id' => $d, 'on' => '2026-01-05', 'entry_type' => 'delivered', 'quantity' => 1, 'reason' => 'Posted'];
    cpost("{$this->base}/contracts/{$draft}/ledger", $body)->assertUnprocessable();
    $this->withHeader('Idempotency-Key', 'activate-0001')->patchJson("{$this->base}/contracts/{$draft}", ['status' => 'active'])->assertOk();
    cpost("{$this->base}/contracts/{$draft}/ledger", $body)->assertCreated();
    cpost("{$this->base}/contracts/{$draft}/ledger", ['on' => '2026-02-11'] + $body)->assertUnprocessable();
    $periods = $this->getJson("{$this->base}/contracts/{$draft}/rollup")->json('data.periods');
    expect($periods)->toHaveCount(2)->and($periods[1]['period_end'])->toBe('2026-02-11');
});

it('manages contacts with a single primary', function (): void {
    $a = cpost("{$this->base}/contacts", ['name' => 'Aso', 'is_primary' => true, 'preferred_language' => 'ckb'])->assertCreated()->json('data.contact');
    $b = cpost("{$this->base}/contacts", ['name' => 'Bahar', 'is_primary' => true, 'email' => 'b@example.com'])->assertCreated()->json('data.contact');
    $this->withHeader('Idempotency-Key', 'contact-edit-01')->patchJson("{$this->base}/contacts/{$a['id']}", ['phone' => '0770'])->assertOk()->assertJsonPath('data.contact.phone', '0770');
    $list = $this->getJson("{$this->base}/contacts")->assertOk()->json('data.contacts');
    expect(collect($list)->where('is_primary', true)->pluck('id')->all())->toBe([$b['id']]);
    cpost("{$this->base}/contacts", ['name' => 'C', 'email' => 'not-an-email'])->assertUnprocessable();
});

it('is owner-only', function (Role $role): void {
    $this->actingAs(asOwner(fn () => User::factory()->role($role)->create()));
    // A role with no client visibility gets 404 (existence is hidden); the producer sees the client and gets 403.
    $denied = fn (TestResponse $r) => expect($r->getStatusCode())->toBeIn([403, 404]);
    $denied($this->getJson("{$this->base}/contracts"));
    $denied(cpost("{$this->base}/contracts", ['title' => 'X', 'starts_on' => '2026-01-01', 'period_unit' => 'month', 'value' => ['amount' => '1', 'currency' => 'USD']]));
    $denied(entry('delivered', 1, '2026-03-02'));
    expect(asOwner(fn () => DB::table('deliverable_ledger')->count()))->toBe(0);
})->with([Role::Producer, Role::ClientViewer, Role::Editor]);

it('isolates contracts by client through the API and through row-level security', function (): void {
    $other = makeClient('Other client');
    $this->getJson("/api/v1/clients/{$other->id}/contracts/{$this->contract}/rollup")->assertNotFound();
    cpost("/api/v1/clients/{$other->id}/contracts/{$this->contract}/ledger", ['deliverable_id' => $this->reel, 'on' => '2026-03-02', 'entry_type' => 'delivered', 'quantity' => 1, 'reason' => 'x'])->assertNotFound();
    $this->getJson("/api/v1/clients/{$other->id}/contracts")->assertOk()->assertJsonCount(0, 'data.contracts');
    entry('delivered', 1, '2026-03-02')->assertCreated();
    $scope = app(DatabaseScope::class);
    foreach (['contracts', 'contract_deliverables', 'deliverable_ledger', 'client_contacts'] as $table) {
        expect($scope->runAsClient(ClientId::fromString($other->id), fn () => DB::table($table)->count()))->toBe(0);
        expect($scope->runAsClient(ClientId::fromString($this->client->id), fn () => DB::table($table)->count()))->toBeGreaterThanOrEqual($table === 'client_contacts' ? 0 : 1);
    }
    expect(fn () => $scope->runAsClient(ClientId::fromString($other->id), fn () => DB::transaction(fn () => DB::table('deliverable_ledger')->insert([
        'id' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'contract_id' => $this->contract, 'deliverable_id' => $this->reel, 'period_start' => '2026-03-01',
        'occurred_on' => '2026-03-02', 'entry_type' => 'delivered', 'quantity' => 1, 'reason' => 'forged', 'idempotency_key' => str_repeat('a', 64), 'request_hash' => str_repeat('b', 64),
        'created_by' => $this->owner->id, 'created_at' => now(),
    ]))))->toThrow(QueryException::class);
    expect(asOwner(fn () => Contract::query()->count()))->toBe(1);
});

it('lists the work and archive tabs from real rows only', function (): void {
    $this->getJson("{$this->base}/work")->assertOk()->assertJsonCount(0, 'data.runs');
    $this->getJson("{$this->base}/archive")->assertOk()->assertJsonCount(0, 'data.artifacts');
    $run = makeRun($this->client);
    makeRun(makeClient('Another'));
    $this->getJson("{$this->base}/work")->assertOk()->assertJsonCount(1, 'data.runs')->assertJsonPath('data.runs.0.id', $run->id);
});
