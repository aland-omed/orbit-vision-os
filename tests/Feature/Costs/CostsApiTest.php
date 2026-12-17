<?php

declare(strict_types=1);

use App\Modules\Costs\Application\RecordCost;
use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function costUser(Role $role): User
{
    return asOwner(fn () => User::factory()->role($role)->create());
}

beforeEach(function (): void {
    $this->a = makeClient('Client A');
    $this->b = makeClient('Client B');
    foreach ([[$this->a, '0.40', 'anthropic', '2026-11-01T10:00:00Z'], [$this->a, '0.10', 'openai', '2026-11-02T10:00:00Z'], [$this->b, '1.00', 'anthropic', '2026-11-02T11:00:00Z']] as [$client, $usd, $provider, $at]) {
        $run = makeRun($client);
        $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 's', 'role_key' => 'researcher', 'status' => 'completed']));
        app(RecordCost::class)->handle(new CostEntry(provider: $provider, model: 'm', operation: 'agent.step', usdEstimate: Usd::of($usd), idempotencyKey: 'api:'.Str::uuid7(), stepId: $step->id, occurredAt: CarbonImmutable::parse($at)));
    }
});

it('lists ledger rows with totals labeled as estimates', function (): void {
    $res = $this->actingAs(costUser(Role::Owner))->getJson('/api/v1/costs')->assertOk();

    $providers = $res->json('data.totals.by_provider');
    ksort($providers);

    expect($res->json('data.estimate'))->toBeTrue()
        ->and($res->json('data.totals.usd_estimate'))->toBe('1.500000')
        ->and($providers)->toBe(['anthropic' => '1.400000', 'openai' => '0.100000'])
        ->and($res->json('data.totals.by_client'))->toEqual([$this->a->id => '0.500000', $this->b->id => '1.000000'])
        ->and($res->json('data.entries'))->toHaveCount(3);
});

it('filters by client and time window', function (): void {
    $res = $this->actingAs(costUser(Role::Producer))->getJson("/api/v1/costs?client={$this->a->id}&from=2026-11-02T00:00:00Z&to=2026-11-03T00:00:00Z")->assertOk();

    expect($res->json('data.totals.usd_estimate'))->toBe('0.100000')
        ->and(array_column($res->json('data.entries'), 'provider'))->toBe(['openai']);
});

it('applies the timezone offset of the window', function (): void {
    // 2026-11-02T00:00+03:00 is 2026-11-01T21:00Z: only the rows at 10:00Z and 11:00Z on 2 November and none from 1 November.
    $res = $this->actingAs(costUser(Role::Owner))->getJson('/api/v1/costs?from='.urlencode('2026-11-02T00:00:00+03:00'))->assertOk();
    expect($res->json('data.totals.usd_estimate'))->toBe('1.100000');

    $late = $this->actingAs(costUser(Role::Owner))->getJson('/api/v1/costs?from='.urlencode('2026-11-01T12:00:00+03:00').'&to='.urlencode('2026-11-01T14:00:00+03:00'))->assertOk();
    expect($late->json('data.totals.usd_estimate'))->toBe('0.400000');
});

it('pages entries while totals cover every matching row', function (): void {
    $res = $this->actingAs(costUser(Role::Owner))->getJson('/api/v1/costs?limit=2')->assertOk();
    expect($res->json('data.entries'))->toHaveCount(2)
        ->and($res->json('data.has_more'))->toBeTrue()
        ->and($res->json('data.totals.usd_estimate'))->toBe('1.500000');
});

it('is limited to roles that may view costs', function (Role $role, int $status): void {
    $this->actingAs(costUser($role))->getJson('/api/v1/costs')->assertStatus($status);
})->with([[Role::Owner, 200], [Role::Producer, 200], [Role::Editor, 403], [Role::Videographer, 403], [Role::ClientViewer, 403]]);

it('returns empty totals as JSON objects', function (): void {
    $res = $this->actingAs(costUser(Role::Owner))->getJson('/api/v1/costs?from=2030-01-01T00:00:00Z')->assertOk();
    expect($res->getContent())->toContain('"by_provider":{}')->toContain('"by_client":{}');
});

it('validates filters', function (): void {
    $this->actingAs(costUser(Role::Owner))->getJson('/api/v1/costs?client=abc')->assertStatus(422)->assertJsonPath('error.code', 'invalid_input');
});
