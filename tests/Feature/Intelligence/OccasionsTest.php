<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Infrastructure\Occasion;
use App\Modules\Occasions\Application\OpenVerificationTasks;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-03-10 09:00:00');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create(['name' => 'Dana Verifier']));
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
});

afterEach(fn () => CarbonImmutable::setTestNow());

function occPost(string $url, array $data, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? 'occ:'.Str::uuid7())->postJson($url, $data);
}

function occCreate(array $over = [], ?string $key = null): TestResponse
{
    return occPost('/api/v1/occasions', $over + ['tier' => 'krg', 'name' => 'Newroz', 'date_rule' => ['kind' => 'fixed', 'month' => 3, 'day' => 21], 'requires_announcement' => false, 'source_url' => 'https://gov.krd/holidays', 'notes' => null], $key);
}

it('says the registry is empty instead of inventing occasions', function (): void {
    $this->getJson('/api/v1/occasions?year=2026')->assertOk()->assertJsonPath('data.registry_empty', true)->assertJsonPath('data.occasions', []);
});

it('records the signed-in person as verifier, never a body field', function (): void {
    occCreate(['verified_by' => 'Someone Else'])->assertStatus(422);
    $res = occCreate()->assertCreated();
    expect($res->json('data.occasion.verified_by'))->toBe('Dana Verifier')->and($res->json('data.occasion.checked_at'))->toStartWith('2026-03-10');
    $this->getJson('/api/v1/occasions?year=2026')->assertJsonPath('data.registry_empty', false)->assertJsonPath('data.occasions.0.date.status', 'confirmed')->assertJsonPath('data.occasions.0.date.gregorian', '2026-03-21');
});

it('refuses entries without an allowed source, with a future check date, or with Hijri not marked as announced', function (): void {
    occCreate(['source_url' => 'https://example.com/x'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_occasion');
    occCreate(['source_url' => 'http://gov.krd/x'])->assertStatus(422);
    occCreate(['checked_at' => '2026-04-01'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_occasion');
    occCreate(['name' => 'Eid', 'tier' => 'religious', 'date_rule' => ['kind' => 'hijri', 'month' => 10, 'day' => 1], 'requires_announcement' => false])->assertStatus(422);
    expect(asOwner(fn () => Occasion::query()->count()))->toBe(0);
});

it('never presents an announcement-dependent date as confirmed', function (): void {
    occCreate(['name' => 'Eid al-Fitr', 'tier' => 'religious', 'date_rule' => ['kind' => 'hijri', 'month' => 10, 'day' => 1], 'requires_announcement' => true])->assertCreated();
    occCreate(['name' => 'Fixed but announced', 'tier' => 'krg', 'date_rule' => ['kind' => 'fixed', 'month' => 5, 'day' => 1], 'requires_announcement' => true])->assertCreated();
    $list = $this->getJson('/api/v1/occasions?year=2026')->assertOk();
    foreach ($list->json('data.occasions') as $o) {
        expect($o['date']['status'])->toBe('tentative')->and($o['date']['window'])->toHaveCount(2)->and($o['date']['label'])->toContain('Tentative')->and($o['date']['announcement'])->toBeNull();
    }
});

it('confirms a date only with a recorded announcement from an allowed source, once per year', function (): void {
    $id = occCreate(['name' => 'Eid al-Fitr', 'tier' => 'religious', 'date_rule' => ['kind' => 'hijri', 'month' => 10, 'day' => 1], 'requires_announcement' => true])->assertCreated()->json('data.occasion.id');
    $body = ['year' => 2026, 'date' => '2026-03-20', 'source_url' => 'https://gov.krd/eid', 'announced_on' => '2026-03-09'];
    occPost("/api/v1/occasions/{$id}/announcements", ['source_url' => 'https://example.com/eid'] + $body)->assertStatus(422);
    occPost("/api/v1/occasions/{$id}/announcements", ['announced_on' => '2026-03-25'] + $body)->assertStatus(422);
    occPost("/api/v1/occasions/{$id}/announcements", $body)->assertCreated();
    occPost("/api/v1/occasions/{$id}/announcements", $body)->assertStatus(409)->assertJsonPath('error.code', 'already_announced');
    $o = $this->getJson('/api/v1/occasions?year=2026')->json('data.occasions.0');
    expect($o['date']['status'])->toBe('confirmed')->and($o['date']['gregorian'])->toBe('2026-03-20')->and($o['date']['announcement']['recorded_by'])->toBe('Dana Verifier');
    // Next year has no announcement: tentative again.
    expect($this->getJson('/api/v1/occasions?year=2027')->json('data.occasions.0.date.status'))->toBe('tentative');
});

it('labels dates in Kurdish and Arabic', function (): void {
    occCreate(['name' => 'Eid', 'tier' => 'religious', 'date_rule' => ['kind' => 'hijri', 'month' => 12, 'day' => 10], 'requires_announcement' => true])->assertCreated();
    $ckb = $this->getJson('/api/v1/occasions?year=2026&locale=ckb')->json('data.occasions.0.date.label');
    $ar = $this->getJson('/api/v1/occasions?year=2026&locale=ar')->json('data.occasions.0.date.label');
    expect($ckb)->toContain('کاتی')->and($ar)->toContain('مبدئي');
});

it('replays a write with the same key and refuses the same key with different content', function (): void {
    $a = occCreate([], 'occ:same-key-1')->assertCreated()->json('data.occasion.id');
    $b = occCreate([], 'occ:same-key-1')->assertOk()->json('data.occasion.id');
    expect($b)->toBe($a);
    occCreate(['notes' => 'different'], 'occ:same-key-1')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    occCreate([], 'occ:other-key-22')->assertStatus(409)->assertJsonPath('error.code', 'occasion_exists');
    expect(asOwner(fn () => Occasion::query()->count()))->toBe(1);
});

it('opens one yearly verification task per stale occasion and closes it on re-verification', function (): void {
    $id = occCreate()->assertCreated()->json('data.occasion.id');
    expect(app(OpenVerificationTasks::class)->open(CarbonImmutable::now()))->toBe(0);

    CarbonImmutable::setTestNow('2027-04-01 09:00:00');
    expect($this->getJson('/api/v1/occasions?year=2027')->json('data.occasions.0.needs_reverification'))->toBeTrue();
    $job = app(OpenVerificationTasks::class);
    $job->handle(CarbonImmutable::now());
    $job->handle(CarbonImmutable::now());
    $tasks = $this->getJson('/api/v1/occasions/verification-tasks')->assertOk()->json('data.tasks');
    expect($tasks)->toHaveCount(1)->and($tasks[0]['due_year'])->toBe(2027)->and($tasks[0]['occasion_id'])->toBe($id);

    occPost("/api/v1/occasions/{$id}/verify", ['source_url' => 'https://gov.krd/holidays-2027'])->assertOk()->assertJsonPath('data.occasion.needs_reverification', false)->assertJsonPath('data.occasion.source_url', 'https://gov.krd/holidays-2027');
    expect($this->getJson('/api/v1/occasions/verification-tasks')->json('data.tasks'))->toBe([]);
    // The same year never opens a second task.
    $job->handle(CarbonImmutable::now());
    expect($this->getJson('/api/v1/occasions/verification-tasks')->json('data.tasks'))->toBe([]);
});

it('shows a client-tier occasion only to its own client scope', function (): void {
    $a = makeClient('Client A');
    $b = makeClient('Client B');
    occCreate(['tier' => 'client', 'client_id' => $a->id, 'name' => 'A anniversary'])->assertCreated();
    occCreate(['tier' => 'client', 'name' => 'Missing client'])->assertStatus(422);
    occCreate(['tier' => 'krg', 'client_id' => $a->id, 'name' => 'Wrong tier'])->assertStatus(422);
    $scope = app(DatabaseScope::class);
    expect($scope->runAsClient(ClientId::fromString($a->id), fn () => Occasion::query()->pluck('name')->all()))->toBe(['A anniversary'])
        ->and($scope->runAsClient(ClientId::fromString($b->id), fn () => Occasion::query()->count()))->toBe(0);
});

it('requires permission to write', function (): void {
    $viewer = asOwner(fn () => User::factory()->role(Role::ClientViewer)->create());
    $this->actingAs($viewer);
    occCreate()->assertForbidden();
});
