<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';
require_once __DIR__.'/../../Support/production.php';

use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Production\Infrastructure\Availability;
use App\Modules\Production\Infrastructure\ProductionAssignment;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\Blocker;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    rvLoad();
    $this->withHeader('Accept', 'application/json');
    $this->owner = pdUser(Role::Owner, 'Owner');
    $this->producer = pdUser(Role::Producer, 'Producer');
    $this->cam = pdUser(Role::Videographer, 'Dilshad');
    $this->ed = pdUser(Role::Editor, 'Rebin');
    $this->client = makeClient('Production client');
    $this->url = "/api/v1/clients/{$this->client->id}/production/assignments";
    // Week of Monday 2026-11-09: Dilshad has 16 hours (Tue and Wed), Rebin 20 hours.
    pdAvail($this->cam, '2026-11-10', 8);
    pdAvail($this->cam, '2026-11-11', 8);
    foreach (['2026-11-09', '2026-11-10', '2026-11-12'] as $d) {
        pdAvail($this->ed, $d, 6.5);
    }
});

function pdAssign(array $body, ?string $key = null): TestResponse
{
    return test()->postJson(test()->url, $body, ['Idempotency-Key' => $key ?? 'assign-'.bin2hex(random_bytes(6))]);
}

function pdShootBody(object $t, string $title, float $days, string $date = '2026-11-10'): array
{
    return ['work_item_id' => pdItem($t->client, 'shoot', $title)->id, 'assignee_user_id' => $t->cam->id, 'shoot_days' => $days, 'scheduled_on' => $date];
}

describe('capacity model', function (): void {
    it('assigns within capacity and reports shoot-days and edit-hours per person', function (): void {
        $this->actingAs($this->producer);
        pdAssign(pdShootBody($this, 'Shoot A', 1))->assertCreated()->assertJsonPath('data.assignment.status', 'assigned')->assertJsonPath('data.assignment.effort_hours', 8);
        $people = $this->getJson('/api/v1/production/capacity?week_of=2026-11-12')->assertOk()->assertJsonPath('data.week_start', '2026-11-09')->json('data.people');
        $cam = collect($people)->firstWhere('user_id', $this->cam->id);
        expect($cam['available_hours'])->toBe(16)->and($cam['booked_hours'])->toBe(8)->and($cam['free_hours'])->toBe(8)->and($cam['shoot_days_available'])->toBe(2)->and($cam['shoot_days_booked'])->toBe(1)
            ->and(collect($people)->firstWhere('user_id', $this->ed->id)['available_hours'])->toBe(19.5);
        expect(asOwner(fn () => Event::query()->where('type', 'production.assigned')->count()))->toBe(1);
    });

    it('refuses overbooking with a clear message, records the refusal and writes nothing', function (): void {
        $this->actingAs($this->producer);
        pdAssign(pdShootBody($this, 'Shoot A', 1))->assertCreated();
        pdAssign(pdShootBody($this, 'Shoot B', 1, '2026-11-11'))->assertCreated();
        $res = pdAssign(pdShootBody($this, 'Shoot C', 0.5, '2026-11-11'))->assertStatus(422)->assertJsonPath('error.code', 'capacity_refused')->assertJsonPath('error.details.reason', 'capacity');
        expect($res->json('error.message'))->toBe('Dilshad has 16 hours available in the week of 2026-11-09 and 16 are already booked; 4 more do not fit (0 free).')
            ->and($res->json('error.details.booked_hours'))->toBe(16)
            ->and(asOwner(fn () => ProductionAssignment::query()->count()))->toBe(2)
            ->and(asOwner(fn () => Event::query()->where('type', 'production.capacity_refused')->count()))->toBe(1);
        // The next week has no availability entered: also refused, never assumed.
        pdAssign(pdShootBody($this, 'Shoot D', 1, '2026-11-17'))->assertStatus(422)->assertJsonPath('error.details.reason', 'not_available_that_day');
        // The same refusal in Kurdish and Arabic.
        $this->producer->forceFill(['locale' => 'ckb'])->save();
        expect(pdAssign(pdShootBody($this, 'Shoot E', 1, '2026-11-11'))->json('error.message'))->toContain('Dilshad')->toContain('هەفتەی');
    });

    it('refuses an edit that does not fit the editor hours, and lets exactly the remaining hours in', function (): void {
        $this->actingAs($this->producer);
        $body = fn (string $title, float $h) => ['work_item_id' => pdItem($this->client, 'edit', $title)->id, 'assignee_user_id' => $this->ed->id, 'edit_hours' => $h, 'scheduled_on' => '2026-11-12'];
        pdAssign($body('Edit A', 12))->assertCreated();
        pdAssign($body('Edit B', 8))->assertStatus(422)->assertJsonPath('error.code', 'capacity_refused')->assertJsonPath('error.details.free_hours', 7.5);
        pdAssign($body('Edit C', 7.5))->assertCreated();
    });

    it('serializes bookings per person: a cancelled assignment frees its hours', function (): void {
        $this->actingAs($this->producer);
        $id = pdAssign(pdShootBody($this, 'Shoot A', 2))->assertCreated()->json('data.assignment.id');
        pdAssign(pdShootBody($this, 'Shoot B', 0.5, '2026-11-11'))->assertStatus(422);
        asOwner(fn () => ProductionAssignment::query()->whereKey($id)->update(['status' => 'cancelled']));
        pdAssign(pdShootBody($this, 'Shoot B', 0.5, '2026-11-11'))->assertCreated();
    });
});

describe('assignment rules', function (): void {
    it('is idempotent and refuses the same key with another body', function (): void {
        $this->actingAs($this->producer);
        $body = pdShootBody($this, 'Shoot A', 1);
        $first = pdAssign($body, 'assign-key-1')->assertCreated()->json('data.assignment.id');
        pdAssign($body, 'assign-key-1')->assertOk()->assertJsonPath('data.assignment.id', $first);
        pdAssign($body + ['due_on' => '2026-11-20'], 'assign-key-1')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
        pdAssign($body, 'assign-key-2')->assertStatus(409)->assertJsonPath('error.code', 'assignment_refused');
        expect(asOwner(fn () => ProductionAssignment::query()->count()))->toBe(1);
    });

    it('sends a shoot to a videographer and an edit to an editor, never the other way', function (): void {
        $this->actingAs($this->producer);
        pdAssign(['work_item_id' => pdItem($this->client, 'shoot')->id, 'assignee_user_id' => $this->ed->id, 'shoot_days' => 1, 'scheduled_on' => '2026-11-10'])->assertStatus(422)->assertJsonPath('error.code', 'assignment_refused');
        pdAssign(['work_item_id' => pdItem($this->client, 'edit')->id, 'assignee_user_id' => $this->cam->id, 'edit_hours' => 2, 'scheduled_on' => '2026-11-10'])->assertStatus(422);
        pdAssign(['work_item_id' => pdItem($this->client, 'publish')->id, 'assignee_user_id' => $this->cam->id, 'shoot_days' => 1, 'scheduled_on' => '2026-11-10'])->assertStatus(422);
        pdAssign(['work_item_id' => pdItem($this->client, 'shoot')->id, 'assignee_user_id' => $this->cam->id, 'edit_hours' => 2, 'scheduled_on' => '2026-11-10'])->assertStatus(422);
    });

    it('does not let an edit start before its shoot and ties the brief to a valid production_brief of the client', function (): void {
        $this->actingAs($this->producer);
        $shoot = pdAssign(pdShootBody($this, 'Shoot A', 1, '2026-11-11'))->assertCreated()->json('data.assignment.id');
        $edit = fn (string $date, array $extra = []) => ['work_item_id' => pdItem($this->client, 'edit')->id, 'assignee_user_id' => $this->ed->id, 'edit_hours' => 2, 'scheduled_on' => $date, 'source_assignment_id' => $shoot] + $extra;
        pdAssign($edit('2026-11-10'))->assertStatus(422)->assertSee('before its shoot');
        $bad = pdArtifact($this->client, $this->owner, 'script', ['x' => 1]);
        pdAssign($edit('2026-11-12', ['brief_artifact_id' => $bad]))->assertStatus(422)->assertSee('production_brief');
        $other = makeClient('Other');
        $foreign = pdArtifact($other, $this->owner, 'production_brief', pdBriefContent(), 'producer');
        pdAssign($edit('2026-11-12', ['brief_artifact_id' => $foreign]))->assertStatus(422);
        $good = pdArtifact($this->client, $this->owner, 'production_brief', pdBriefContent(), 'producer');
        pdAssign($edit('2026-11-12', ['brief_artifact_id' => $good]))->assertCreated()->assertJsonPath('data.assignment.brief_artifact_id', $good);
    });

    it('lets only owner and producer assign, and availability only the person or staff', function (): void {
        $this->actingAs($this->cam);
        pdAssign(pdShootBody($this, 'Shoot A', 1))->assertNotFound();
        $this->putJson('/api/v1/production/availability', ['entries' => [['date' => '2026-11-18', 'hours' => 5]]])->assertOk();
        $this->putJson('/api/v1/production/availability', ['user_id' => $this->ed->id, 'entries' => [['date' => '2026-11-18', 'hours' => 5]]])->assertForbidden();
        $this->getJson('/api/v1/production/capacity?week_of=2026-11-18')->assertForbidden();
        $this->actingAs($this->producer)->putJson('/api/v1/production/availability', ['user_id' => $this->ed->id, 'entries' => [['date' => '2026-11-18', 'hours' => 4], ['date' => '2026-11-18', 'hours' => 6]]])->assertOk();
        expect((float) asOwner(fn () => Availability::query()->where('user_id', $this->ed->id)->where('date', '2026-11-18')->value('hours')))->toBe(6.0);
        $this->putJson('/api/v1/production/availability', ['user_id' => $this->owner->id, 'entries' => [['date' => '2026-11-18', 'hours' => 4]]])->assertNotFound();
    });
});

describe('Producer tools', function (): void {
    function pdBriefRun(object $t, string $key = 'brief-run-1'): array
    {
        $run = app(StartWorkflowRun::class)->handle('production_brief', $t->client, ['kind' => 'brief'], $key, 'system');
        rvTick();
        $step = rvStep($run, 'brief');

        return [$run, $step, rvJwt($t, $step)];
    }

    it('validates the production brief on artifact_write', function (): void {
        [, , $jwt] = pdBriefRun($this);
        $content = pdBriefContent();
        $broken = $content;
        unset($broken['shot_list']);
        rvCall('POST', '/internal/v1/artifacts', $jwt, ['kind' => 'production_brief', 'title' => 'Brief', 'content' => $broken], 'brief-write-1')->assertStatus(422)->assertSee('shot_list');
        $dup = $content;
        $dup['shot_list'][] = ['id' => 's1', 'description' => 'again'];
        rvCall('POST', '/internal/v1/artifacts', $jwt, ['kind' => 'production_brief', 'title' => 'Brief', 'content' => $dup], 'brief-write-2')->assertStatus(422)->assertSee('repeats');
        rvCall('POST', '/internal/v1/artifacts', $jwt, ['kind' => 'production_brief', 'title' => 'Brief', 'content' => $content], 'brief-write-3')->assertCreated()->assertJsonPath('data.artifact.kind', 'production_brief');
    });

    it('books through production_assign with the step token', function (): void {
        [, $step, $jwt] = pdBriefRun($this);
        $body = pdShootBody($this, 'Shoot A', 1);
        $res = rvCall('POST', '/internal/v1/production/assignments', $jwt, $body, 'tool-assign-1')->assertCreated();
        expect($res->json('data.assignment.assignee_user_id'))->toBe($this->cam->id);
        rvCall('POST', '/internal/v1/production/assignments', $jwt, $body, 'tool-assign-1')->assertOk()->assertJsonPath('data.assignment.id', $res->json('data.assignment.id'));
        $event = asOwner(fn () => Event::query()->where('type', 'production.assigned')->sole());
        expect($event->step_id)->toBe($step->id)->and($event->role_key)->toBe('producer');
    });

    it('blocks the step with reason capacity when the booking does not fit, and assigns nothing', function (): void {
        [$run, $step, $jwt] = pdBriefRun($this);
        rvCall('POST', '/internal/v1/production/assignments', $jwt, pdShootBody($this, 'Shoot A', 3), 'tool-assign-2')->assertStatus(409)
            ->assertJsonPath('error.code', 'capacity_refused')->assertJsonPath('error.details.reason', 'capacity');
        expect(asOwner(fn () => ProductionAssignment::query()->count()))->toBe(0)
            ->and(rvStep($run, 'brief')->status)->toBe('blocked')
            ->and(asOwner(fn () => Blocker::query()->where('step_id', $step->id)->sole()->reason_code))->toBe('capacity');
        $blocked = asOwner(fn () => Event::query()->where('type', 'step.blocked')->sole());
        expect($blocked->payload['reason_code'])->toBe('capacity')->and($blocked->payload['requested_hours'])->toBe(24);
    });

    it('refuses other roles and tokens without the scope', function (): void {
        $reader = tokenFor($this->client, [CapabilityScope::GraphRead], 'producer');
        rvCall('GET', '/internal/v1/production/capacity?week_of=2026-11-09', $reader)->assertForbidden();
        $agencyWide = tokenFor($this->client, [CapabilityScope::ProductionWrite], 'producer'); // no step: not a role step
        rvCall('GET', '/internal/v1/production/capacity?week_of=2026-11-09', $agencyWide)->assertForbidden();
    });

    it('reads capacity as people and hours', function (): void {
        [, , $jwt] = pdBriefRun($this);
        $people = rvCall('GET', '/internal/v1/production/capacity?week_of=2026-11-09', $jwt)->assertOk()->json('data.people');
        expect(collect($people)->pluck('name')->sort()->values()->all())->toBe(['Dilshad', 'Rebin']);
    });

    it('@live generates a production brief from a script package', function (): void {
        // Needs ANTHROPIC_API_KEY and the producer tools registered in services/agent; run with the live suite.
    })->skip('Live: needs an Anthropic key (docs/LIMITATIONS.md, Phase 4 UI gaps).');
});
