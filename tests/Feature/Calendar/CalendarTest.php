<?php

declare(strict_types=1);

use App\Modules\Calendar\Infrastructure\WorkItem;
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
    $this->client = makeClient('Calendar client');
    $this->base = "/api/v1/clients/{$this->client->id}";
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
    $this->contract = calPost("{$this->base}/contracts", ['title' => 'Retainer', 'starts_on' => '2026-01-01', 'period_unit' => 'month', 'status' => 'active', 'value' => ['amount' => '1500.00', 'currency' => 'USD']])->assertCreated()->json('data.contract.id');
    calPost("{$this->base}/contracts/{$this->contract}/deliverables", ['kind' => 'graphic', 'quantity_per_period' => 12])->assertCreated();
    calPost("{$this->base}/contracts/{$this->contract}/deliverables", ['kind' => 'reel', 'quantity_per_period' => 4])->assertCreated();
});

afterEach(fn () => CarbonImmutable::setTestNow());

function calPost(string $url, array $data, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? 'cal:'.Str::uuid7())->postJson($url, $data);
}

function calItem(string $kind, string $stage, ?string $date, array $depends = [], string $title = 'Item'): TestResponse
{
    return calPost(test()->base.'/work-items', ['kind' => $kind, 'stage' => $stage, 'title' => $title, 'scheduled_on' => $date, 'depends_on' => $depends]);
}

function calMove(string $id, ?string $date, ?string $key = null, string $query = ''): TestResponse
{
    return calPost(test()->base."/work-items/{$id}/schedule{$query}", ['scheduled_on' => $date], $key);
}

/** @return list<string> ids */
function calFill(string $kind, int $count, string $month = '2026-11'): array
{
    $ids = [];
    for ($i = 1; $i <= $count; $i++) {
        $ids[] = calItem($kind, 'publish', sprintf('%s-%02d', $month, $i), [], "{$kind} {$i}")->assertCreated()->json('data.item.id');
    }

    return $ids;
}

describe('contract limits', function (): void {
    it('refuses the 13th graphic on a 12-graphic contract with a clear message and writes nothing', function (): void {
        calFill('graphic', 12);
        $res = calItem('graphic', 'publish', '2026-11-20', [], 'The 13th')->assertStatus(422)
            ->assertJsonPath('error.code', 'scheduling_refused')->assertJsonPath('error.details.reason', 'contract_limit');
        expect($res->json('error.message'))->toBe('This contract allows 12 graphics in November; 12 are already scheduled.')
            ->and($res->json('error.details.limit'))->toBe(12)->and($res->json('error.details.scheduled'))->toBe(12)
            ->and(asOwner(fn () => WorkItem::query()->count()))->toBe(12);

        // The same refusal when an existing unscheduled item is dragged on.
        $spare = calItem('graphic', 'publish', null, [], 'Spare')->assertCreated()->json('data.item.id');
        calMove($spare, '2026-11-25')->assertStatus(422)->assertJsonPath('error.details.reason', 'contract_limit');
        expect(asOwner(fn () => WorkItem::query()->findOrFail($spare)->status))->toBe('unscheduled');
    });

    it('allows exactly 12, lets an item move inside a full period, and frees room when one is moved out or cancelled', function (): void {
        $ids = calFill('graphic', 12);
        calMove($ids[0], '2026-11-28')->assertOk()->assertJsonPath('data.item.scheduled_on', '2026-11-28');
        calMove($ids[1], '2026-12-02')->assertOk();
        calItem('graphic', 'publish', '2026-11-29', [], 'Takes the freed place')->assertCreated();
        asOwner(fn () => WorkItem::query()->findOrFail($ids[2])->update(['status' => 'cancelled']));
        calItem('graphic', 'publish', '2026-11-30', [], 'Takes the cancelled place')->assertCreated();
        calItem('graphic', 'publish', '2026-11-30', [], 'One too many')->assertStatus(422);
    });

    it('counts each deliverable and each period on its own, at the period boundary', function (): void {
        calFill('graphic', 12, '2026-10');
        calItem('graphic', 'publish', '2026-10-31')->assertStatus(422);
        calItem('graphic', 'publish', '2026-11-01')->assertCreated();
        calItem('reel', 'publish', '2026-10-31')->assertCreated();
        // Only publish items count: a shoot or edit never uses the quota.
        calItem('graphic', 'shoot', '2026-10-31')->assertCreated();
    });

    it('uses the contract period start, not the calendar month, and refuses dates outside the contract', function (): void {
        $client = makeClient('Mid month');
        $base = "/api/v1/clients/{$client->id}";
        $c = calPost("{$base}/contracts", ['title' => 'Mid', 'starts_on' => '2026-01-15', 'ends_on' => '2026-06-14', 'period_unit' => 'month', 'status' => 'active', 'value' => ['amount' => '10.00', 'currency' => 'USD']])->assertCreated()->json('data.contract.id');
        calPost("{$base}/contracts/{$c}/deliverables", ['kind' => 'graphic', 'quantity_per_period' => 1])->assertCreated();
        $post = fn (string $date) => calPost("{$base}/work-items", ['kind' => 'graphic', 'stage' => 'publish', 'title' => 'G', 'scheduled_on' => $date]);
        $post('2026-02-14')->assertCreated();
        $post('2026-01-20')->assertStatus(422)->assertJsonPath('error.details.reason', 'contract_limit')
            ->assertJsonPath('error.message', 'This contract allows 1 graphics in the period starting 15 January 2026; 1 are already scheduled.');
        $post('2026-02-15')->assertCreated();
        $post('2026-02-20')->assertStatus(422);
        $post('2026-01-14')->assertStatus(422)->assertJsonPath('error.details.reason', 'outside_contract');
        $post('2026-06-15')->assertStatus(422)->assertJsonPath('error.details.reason', 'outside_contract');
        calPost("{$base}/work-items", ['kind' => 'story', 'stage' => 'publish', 'title' => 'S', 'scheduled_on' => '2026-03-01'])->assertStatus(422)->assertJsonPath('error.details.reason', 'no_deliverable');
    });

    it('uses carried over and adjusted units from the ledger rollup', function (): void {
        $graphic = calPost("{$this->base}/contracts/{$this->contract}/deliverables", ['kind' => 'story', 'quantity_per_period' => 2])->assertCreated()->json('data.deliverable.id');
        calPost("{$this->base}/contracts/{$this->contract}/ledger", ['deliverable_id' => $graphic, 'on' => '2026-11-01', 'entry_type' => 'adjusted', 'quantity' => 1, 'reason' => 'Bonus story'])->assertCreated();
        foreach (['01', '02', '03'] as $d) {
            calItem('story', 'publish', "2026-11-{$d}")->assertCreated();
        }
        calItem('story', 'publish', '2026-11-04')->assertStatus(422)->assertJsonPath('error.details.limit', 3);
    });

    it('speaks Kurdish and Arabic when asked and falls back to English', function (): void {
        calFill('graphic', 12);
        $body = ['kind' => 'graphic', 'stage' => 'publish', 'title' => 'X', 'scheduled_on' => '2026-11-20'];
        $ckb = calPost("{$this->base}/work-items?locale=ckb", $body)->assertStatus(422)->json('error.message');
        $ar = calPost("{$this->base}/work-items?locale=ar", $body)->assertStatus(422)->json('error.message');
        $xx = calPost("{$this->base}/work-items?locale=xx", $body)->assertStatus(422)->json('error.message');
        expect($ckb)->toContain('12')->and($ckb)->not->toBe($xx)->and($ar)->toContain('12')->and($ar)->not->toBe($xx)->and($xx)->toStartWith('This contract allows 12 graphics');
    });
});

describe('dependencies', function (): void {
    it('refuses an edit before its shoot and a publish before its edit, in both directions', function (): void {
        $shoot = calItem('reel', 'shoot', '2026-11-10', [], 'Shoot')->assertCreated()->json('data.item.id');
        calItem('reel', 'edit', '2026-11-09', [$shoot], 'Edit')->assertStatus(422)->assertJsonPath('error.details.reason', 'dependency_order');
        $edit = calItem('reel', 'edit', '2026-11-12', [$shoot], 'Edit')->assertCreated()->json('data.item.id');
        $publish = calItem('reel', 'publish', '2026-11-14', [$edit], 'Publish')->assertCreated()->json('data.item.id');

        $res = calMove($publish, '2026-11-11')->assertStatus(422)->assertJsonPath('error.details.reason', 'dependency_order');
        expect($res->json('error.message'))->toContain('"Publish" cannot be on 11 November 2026')->toContain('"Edit"')->toContain('12 November 2026');
        // A prerequisite cannot jump past what depends on it.
        calMove($shoot, '2026-11-13')->assertStatus(422)->assertJsonPath('error.details.other_id', $edit);
        calMove($edit, '2026-11-15')->assertStatus(422);
        // The same day is allowed; so is moving the whole chain later in the right order.
        calMove($publish, '2026-11-12')->assertOk();
        calMove($publish, '2026-11-20')->assertOk();
        calMove($edit, '2026-11-18')->assertOk();
        calMove($shoot, '2026-11-18')->assertOk();
        expect(asOwner(fn () => WorkItem::query()->findOrFail($publish)->scheduledOn()))->toBe('2026-11-20');
    });

    it('lets an unscheduled neighbour wait, and refuses a dependency that runs the wrong way or does not exist', function (): void {
        $shoot = calItem('reel', 'shoot', null, [], 'Shoot')->assertCreated()->json('data.item.id');
        $edit = calItem('reel', 'edit', '2026-11-05', [$shoot], 'Edit')->assertCreated()->json('data.item.id');
        calMove($shoot, '2026-11-06')->assertStatus(422);
        calMove($shoot, '2026-11-04')->assertOk();
        calItem('reel', 'shoot', null, [$edit], 'Backwards')->assertUnprocessable();
        calItem('reel', 'edit', null, [(string) Str::uuid()], 'Ghost')->assertUnprocessable();
        calMove($edit, null)->assertOk()->assertJsonPath('data.item.status', 'unscheduled');
    });

    it('refuses to move an item that is done', function (): void {
        $id = calItem('graphic', 'publish', '2026-11-05', [], 'Done one')->assertCreated()->json('data.item.id');
        asOwner(fn () => WorkItem::query()->findOrFail($id)->update(['status' => 'done']));
        calMove($id, '2026-11-06')->assertStatus(422)->assertJsonPath('error.details.reason', 'not_movable');
    });
});

describe('idempotency and access', function (): void {
    it('returns the stored answer for a repeated key and refuses the key with a different body', function (): void {
        $first = calPost("{$this->base}/work-items", ['kind' => 'graphic', 'stage' => 'publish', 'title' => 'Once', 'scheduled_on' => '2026-11-03'], 'cal-key-0001')->assertCreated();
        $again = calPost("{$this->base}/work-items", ['kind' => 'graphic', 'stage' => 'publish', 'title' => 'Once', 'scheduled_on' => '2026-11-03'], 'cal-key-0001')->assertOk();
        expect($again->json('data.item.id'))->toBe($first->json('data.item.id'))->and(asOwner(fn () => WorkItem::query()->count()))->toBe(1);
        calPost("{$this->base}/work-items", ['kind' => 'graphic', 'stage' => 'publish', 'title' => 'Other', 'scheduled_on' => '2026-11-03'], 'cal-key-0001')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');

        $id = $first->json('data.item.id');
        calMove($id, '2026-11-09', 'cal-move-001')->assertOk();
        calMove($id, '2026-11-09', 'cal-move-001')->assertOk();
        calMove($id, '2026-11-10', 'cal-move-001')->assertStatus(409);
        calPost("{$this->base}/work-items", ['kind' => 'graphic', 'stage' => 'publish', 'title' => 'x'], 'short')->assertUnprocessable();
    });

    it('replays a refusal as a refusal and never creates a hidden row', function (): void {
        calFill('graphic', 12);
        $body = ['kind' => 'graphic', 'stage' => 'publish', 'title' => 'No room', 'scheduled_on' => '2026-11-27'];
        calPost("{$this->base}/work-items", $body, 'cal-refused-1')->assertStatus(422);
        calPost("{$this->base}/work-items", $body, 'cal-refused-1')->assertStatus(422);
        expect(asOwner(fn () => WorkItem::query()->count()))->toBe(12);
    });

    it('is owner only for writes, and checks the client for reads', function (): void {
        $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
        $this->actingAs($producer);
        expect(calItem('graphic', 'publish', '2026-11-03')->status())->toBeIn([403, 404])
            ->and($this->getJson("{$this->base}/calendar?from=2026-11-01&to=2026-11-30")->status())->toBeIn([403, 404]);
        $viewer = asOwner(fn () => User::factory()->role(Role::ClientViewer)->create());
        $this->actingAs($viewer);
        expect(calItem('graphic', 'publish', '2026-11-03')->status())->toBeIn([403, 404]);
        expect(asOwner(fn () => WorkItem::query()->count()))->toBe(0);
    });

    it('does not let one client touch or depend on another client\'s items', function (): void {
        $other = makeClient('Other');
        $mine = calItem('graphic', 'publish', '2026-11-03')->assertCreated()->json('data.item.id');
        $theirs = $this->postJson("/api/v1/clients/{$other->id}/work-items/{$mine}/schedule", ['scheduled_on' => '2026-11-04'], ['Idempotency-Key' => 'cal-cross-0001']);
        expect($theirs->status())->toBe(404);
        expect(asOwner(fn () => WorkItem::query()->findOrFail($mine)->scheduledOn()))->toBe('2026-11-03');
        $reel = calItem('reel', 'shoot', null)->assertCreated()->json('data.item.id');
        $this->postJson("/api/v1/clients/{$other->id}/work-items", ['kind' => 'reel', 'stage' => 'edit', 'title' => 'x', 'depends_on' => [$reel]], ['Idempotency-Key' => 'cal-cross-0002'])->assertUnprocessable();
    });
});

describe('calendar read', function (): void {
    it('returns items, the remaining deliverables and an honest empty occasions note', function (): void {
        calFill('graphic', 5);
        $shoot = calItem('reel', 'shoot', '2026-11-10', [], 'Shoot')->assertCreated()->json('data.item.id');
        calItem('reel', 'edit', '2026-11-12', [$shoot], 'Edit')->assertCreated();
        calItem('graphic', 'publish', null, [], 'Tray')->assertCreated();
        $res = $this->getJson("{$this->base}/calendar?from=2026-11-01&to=2026-11-30")->assertOk();
        $rows = collect($res->json('data.remaining'))->keyBy('kind');
        expect($rows['graphic'])->toMatchArray(['owed' => 12, 'scheduled' => 5, 'left_to_schedule' => 7, 'period_start' => '2026-11-01'])
            ->and($rows['reel']['left_to_schedule'])->toBe(4)
            ->and($res->json('data.items'))->toHaveCount(8)
            ->and(collect($res->json('data.items'))->firstWhere('title', 'Edit')['depends_on'])->toBe([$shoot])
            ->and($res->json('data.occasions'))->toBe([])->and($res->json('data.occasions_note'))->toContain('no verified entry');
        $this->getJson("{$this->base}/calendar?from=2026-11-01&to=2027-03-30")->assertUnprocessable();
        $this->getJson("{$this->base}/calendar?from=2026-11-05&to=2026-11-01")->assertUnprocessable();
    });

    it('lists registry occasions in the window, fixed and dated, and keeps Hijri ones apart', function (): void {
        asOwner(function (): void {
            foreach ([['Newroz', 'krg', ['kind' => 'fixed', 'month' => 11, 'day' => 21], false], ['Dated day', 'iraq', ['kind' => 'dated', 'dates' => ['2026-11-15', '2027-11-15']], false], ['Moon day', 'religious', ['kind' => 'hijri', 'month' => 3, 'day' => 12], true], ['Elsewhere', 'iraq', ['kind' => 'fixed', 'month' => 3, 'day' => 1], false]] as [$name, $tier, $rule, $announce]) {
                DB::table('occasions')->insert(['id' => (string) Str::uuid7(), 'tier' => $tier, 'name' => $name, 'date_rule' => json_encode($rule), 'requires_announcement' => $announce,
                    'source_url' => 'https://gov.krd/x', 'checked_at' => now(), 'verified_by' => 'Owner', 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        $data = $this->getJson("{$this->base}/calendar?from=2026-11-01&to=2026-11-30")->assertOk()->json('data');
        expect(array_map(fn ($o) => [$o['name'], $o['date']], $data['occasions']))->toBe([['Dated day', '2026-11-15'], ['Newroz', '2026-11-21']])
            ->and(array_column($data['occasions_undated'], 'name'))->toBe(['Moon day'])->and($data['occasions_note'])->toBeNull();
    });
});

describe('row-level security', function (): void {
    it('hides one client\'s work items and dependencies from another client\'s scope', function (): void {
        $other = makeClient('Hidden');
        $a = calItem('reel', 'shoot', '2026-11-03')->assertCreated()->json('data.item.id');
        calItem('reel', 'edit', '2026-11-04', [$a])->assertCreated();
        $scope = app(DatabaseScope::class);
        expect($scope->runAsClient(ClientId::fromString($other->id), fn () => [DB::select('select id from work_items'), DB::select('select id from work_item_dependencies')]))->toBe([[], []])
            ->and($scope->runAsClient(ClientId::fromString($this->client->id), fn () => count(DB::select('select id from work_items'))))->toBe(2);
        // A client scope cannot write a row for another client.
        expect(fn () => $scope->runAsClient(ClientId::fromString($other->id), fn () => DB::table('work_items')->insert([
            'id' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'kind' => 'graphic', 'stage' => 'publish', 'title' => 'x', 'status' => 'unscheduled', 'created_by' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ])))->toThrow(QueryException::class);
        // The runtime role cannot delete.
        expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::statement('delete from work_items'))))->toThrow(QueryException::class);
    });
});
