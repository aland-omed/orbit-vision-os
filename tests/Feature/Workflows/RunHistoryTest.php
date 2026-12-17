<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Roles\Application\LoadRolePrompts;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/* p2.history backend: GET /api/v1/runs, GET /api/v1/runs/{id}, GET /api/v1/roles over real rows. */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    app(LoadWorkflowDefinitions::class)->handleAll();
    asOwner(fn () => app(LoadRolePrompts::class)->handle());
    $this->clientA = makeClient('Hawler Bakery');
    $this->clientB = makeClient('Duhok Motors');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
});

function rhRun(object $client): WorkflowRun
{
    return app(StartWorkflowRun::class)->handle('occasion_brief', $client, ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], (string) Str::uuid7(), 'system');
}

it('lists runs newest first with filters and a cursor, and leaves out nothing it can see', function (): void {
    $a = rhRun($this->clientA);
    usleep(2000);
    $b = rhRun($this->clientB);
    usleep(2000);
    $c = rhRun($this->clientA);

    $all = $this->actingAs($this->owner)->getJson('/api/v1/runs')->assertOk();
    expect(array_column($all->json('data.runs'), 'id'))->toBe([$c->id, $b->id, $a->id])
        ->and($all->json('data.runs.0'))->toMatchArray(['client_name' => 'Hawler Bakery', 'definition_key' => 'occasion_brief', 'status' => 'queued', 'step_count' => 2])
        ->and($all->json('data.next_before'))->toBeNull();

    $page = $this->actingAs($this->owner)->getJson('/api/v1/runs?limit=2')->assertOk();
    expect(array_column($page->json('data.runs'), 'id'))->toBe([$c->id, $b->id])->and($page->json('data.next_before'))->toBe($b->id);
    $next = $this->actingAs($this->owner)->getJson('/api/v1/runs?limit=2&before='.$b->id)->assertOk();
    expect(array_column($next->json('data.runs'), 'id'))->toBe([$a->id])->and($next->json('data.next_before'))->toBeNull();

    $byClient = $this->actingAs($this->owner)->getJson('/api/v1/runs?client='.$this->clientB->id)->json('data.runs');
    expect(array_column($byClient, 'id'))->toBe([$b->id]);
    expect($this->actingAs($this->owner)->getJson('/api/v1/runs?status=completed')->json('data.runs'))->toBe([]);
    expect($this->actingAs($this->owner)->getJson('/api/v1/runs?definition=occasion_brief')->json('data.runs'))->toHaveCount(3);
    expect($this->actingAs($this->owner)->getJson('/api/v1/runs?from=2999-01-01T00:00:00Z')->json('data.runs'))->toBe([]);
    $this->actingAs($this->owner)->getJson('/api/v1/runs?status=bogus')->assertStatus(422);
    $this->actingAs($this->owner)->getJson('/api/v1/runs?before='.Str::uuid())->assertStatus(422);
});

it('requires view-office and a session', function (): void {
    $this->getJson('/api/v1/runs')->assertUnauthorized();
    $viewer = asOwner(fn () => User::factory()->role(Role::ClientViewer)->create());
    $this->actingAs($viewer)->getJson('/api/v1/runs')->assertForbidden();
    $this->actingAs($viewer)->getJson('/api/v1/roles')->assertForbidden();
    $this->actingAs($viewer)->getJson('/api/v1/runs/'.Str::uuid())->assertForbidden();
});

it('shows the inspector from persisted rows: steps, context pack, tool events, timeline and costs', function (): void {
    $run = rhRun($this->clientA);
    app(StartReadySteps::class)->handle();
    $step = asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', 'discover')->firstOrFail());
    asOwner(function () use ($run, $step): void {
        foreach ([['tool.invoked', ['tool' => 'mcp__orbit__web_fetch', 'ok' => true, 'duration_ms' => 120]], ['tool.denied', ['tool' => 'mcp__orbit__x', 'reason' => 'scope']]] as [$type, $payload]) {
            DB::table('events')->insert([
                'id' => (string) Str::uuid(), 'type' => $type, 'occurred_at' => now(), 'run_id' => $run->id, 'step_id' => $step->id,
                'role_key' => 'researcher', 'client_id' => $run->client_id, 'actor' => 'role:researcher', 'summary' => $type,
                'payload' => json_encode($payload), 'source' => 'agent_sdk_hook',
            ]);
        }
    });

    $res = $this->actingAs($this->owner)->getJson("/api/v1/runs/{$run->id}")->assertOk();
    $d = $res->json('data');
    expect($d['run'])->toMatchArray(['id' => $run->id, 'client_name' => 'Hawler Bakery', 'definition_key' => 'occasion_brief'])
        ->and(array_column($d['steps'], 'key'))->toBe(['discover', 'assess'])
        ->and($d['steps'][0]['context_pack'])->toHaveKeys(['version', 'token_estimate', 'included_refs'])
        ->and($d['steps'][1]['context_pack'])->toBeNull()
        ->and($d['tool_executions'])->toHaveCount(2)
        ->and($d['tool_executions'][0])->toMatchArray(['tool' => 'mcp__orbit__web_fetch', 'ok' => true, 'denied' => false, 'duration_ms' => 120])
        ->and($d['tool_executions'][1])->toMatchArray(['denied' => true, 'ok' => false, 'reason' => 'scope'])
        ->and(array_column($d['events'], 'type'))->toContain('tool.denied')
        ->and($d['events_truncated'])->toBeFalse()
        ->and($d['consultations'])->toBe([])
        ->and($d['costs'])->toMatchArray(['estimate' => true, 'total_usd' => '0.000000', 'entries' => []]);
});

it('404s a run that does not exist', function (): void {
    $this->actingAs($this->owner)->getJson('/api/v1/runs/'.Str::uuid())->assertNotFound();
});

it('lists roles with prompt versions and the budgets of the steps that use them', function (): void {
    $res = $this->actingAs($this->owner)->getJson('/api/v1/roles')->assertOk();
    $roles = collect($res->json('data.roles'))->keyBy('key');
    expect($roles)->toHaveKey('researcher')
        ->and($roles['researcher']['active_version'])->toBe(2)
        ->and($roles['researcher']['versions'][0])->toHaveKeys(['version', 'label', 'status', 'system_prompt', 'checksum', 'tools', 'subagents'])
        ->and($roles['researcher']['versions'][0]['label'])->toBe('researcher@2');
    $discover = collect($roles['researcher']['budgets'])->firstWhere('step_key', 'discover');
    expect($discover)->toMatchArray(['definition_key' => 'occasion_brief', 'max_budget_usd' => '4.00', 'max_turns' => 30]);
});
