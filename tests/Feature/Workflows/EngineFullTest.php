<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';
require_once __DIR__.'/../../Support/engine_full.php';
require_once __DIR__.'/../../Support/director.php';

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Director\Domain\DirectorAgent;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\CancelRun;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Domain\InvalidWorkflowDefinition;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\Consultation;
use App\Modules\Workflows\Infrastructure\ContextPack;
use App\Modules\Workflows\Infrastructure\InterruptAgentStep;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * p2.engine_full: parallel groups, consultations, the revision round limit and per-client monthly
 * budget blockers, all through the dispatcher with a FakeAgentService.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    rvLoad();
    asOwner(fn () => app(LoadWorkflowDefinitions::class)->handleAll());
    $this->client = makeClient('Hawler Bakery');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
});

function efStart(object $t, string $definition, string $key = 'ef-1'): WorkflowRun
{
    return app(StartWorkflowRun::class)->handle($definition, $t->client, ['kind' => 'test'], $key);
}

/** Ticks until the step runs, then completes it with the given envelope. */
function efFinish(object $t, WorkflowRun $run, string $key, ?array $envelope = null): RunStep
{
    rvTick();
    $step = rvStep($run, $key);
    expect($step->status)->toBe('running');
    rvComplete($t, $step, $envelope ?? efOutput())->assertOk();

    return rvStep($run, $key);
}

function efStatuses(WorkflowRun $run, array $keys): array
{
    return array_map(fn (string $k): string => rvStep($run, $k)->status, $keys);
}

// ---- 1. parallel groups -------------------------------------------------------------------------

function efFan(): void
{
    efDefine('ef_fan', [
        efStep('intake'),
        efStep('a', 'strategist', ['intake'], ['parallel_group' => 'angles']),
        efStep('b', 'strategist', ['intake'], ['parallel_group' => 'angles']),
        efStep('c', 'strategist', ['intake'], ['parallel_group' => 'angles']),
        efStep('merge', 'strategist', ['a', 'b', 'c']),
    ]);
}

it('starts the steps of a parallel group together and holds their dependents until the whole group is done', function (): void {
    efFan();
    $run = efStart($this, 'ef_fan');
    efFinish($this, $run, 'intake');

    $report = rvTick();
    expect($report['queued'])->toHaveCount(3)
        ->and($report['started'])->toHaveCount(3)
        ->and(efStatuses($run, ['a', 'b', 'c', 'merge']))->toBe(['running', 'running', 'running', 'pending']);

    rvComplete($this, rvStep($run, 'a'), efOutput())->assertOk();
    rvComplete($this, rvStep($run, 'b'), efOutput())->assertOk();
    rvTick();
    expect(efStatuses($run, ['a', 'b', 'c', 'merge']))->toBe(['completed', 'completed', 'running', 'pending']);

    rvComplete($this, rvStep($run, 'c'), efOutput())->assertOk();
    rvTick();
    expect(rvStep($run, 'merge')->status)->toBe('running');
});

it('starts a group within the concurrency cap and the rest as slots free', function (): void {
    config(['orbit.max_concurrent_steps' => 2]);
    efFan();
    $run = efStart($this, 'ef_fan');
    efFinish($this, $run, 'intake');

    expect(rvTick()['started'])->toHaveCount(2)
        ->and(efStatuses($run, ['a', 'b', 'c']))->toBe(['running', 'running', 'queued']);

    rvComplete($this, rvStep($run, 'a'), efOutput())->assertOk();
    expect(rvTick()['started'])->toHaveCount(1)
        ->and(efStatuses($run, ['a', 'b', 'c', 'merge']))->toBe(['completed', 'running', 'running', 'pending']);
});

it('keeps a parallel group together ahead of an unrelated step queued after its first member', function (): void {
    config(['orbit.max_concurrent_steps' => 3]);
    efDefine('ef_solo', [efStep('only')]);
    efFan();
    $fan = efStart($this, 'ef_fan', 'ef-fan');
    efFinish($this, $fan, 'intake');
    $solo = efStart($this, 'ef_solo', 'ef-solo');
    // By creation time the queue reads: a, b, the lone step, c. Without grouping the lone step
    // would take the third slot and c would wait.
    asOwner(function () use ($fan, $solo): void {
        RunStep::query()->where('run_id', $fan->id)->whereIn('key', ['a', 'b'])->update(['created_at' => now()->subSeconds(2)]);
        RunStep::query()->where('run_id', $solo->id)->update(['created_at' => now()]);
        RunStep::query()->where('run_id', $fan->id)->where('key', 'c')->update(['created_at' => now()->addSeconds(2)]);
    });

    rvTick();

    expect(efStatuses($fan, ['a', 'b', 'c']))->toBe(['running', 'running', 'running'])
        ->and(rvStep($solo, 'only')->status)->toBe('queued');
});

it('refuses a parallel group whose members take different inputs, or one that depends on itself', function (): void {
    $bad = ['key' => 'ef_bad', 'version' => 1, 'name' => 'x', 'budget_usd' => '20.00', 'requires_client' => true, 'steps' => [
        efStep('intake'),
        efStep('a', 'strategist', ['intake'], ['parallel_group' => 'g']),
        efStep('b', 'strategist', [], ['parallel_group' => 'g']),
    ]];
    expect(fn () => WorkflowDefinition::fromArray($bad, null))->toThrow(InvalidWorkflowDefinition::class, 'same input_from');

    $self = $bad;
    $self['steps'] = [efStep('a', 'strategist', [], ['parallel_group' => 'g']), efStep('b', 'strategist', ['a'], ['parallel_group' => 'g'])];
    expect(fn () => WorkflowDefinition::fromArray($self, null))->toThrow(InvalidWorkflowDefinition::class, 'same input_from');

    $gated = $bad;
    $gated['steps'] = [efStep('a', 'strategist', [], ['parallel_group' => 'g']), efStep('b', 'strategist', [], ['parallel_group' => 'g', 'gate' => 'approval:brief'])];
    expect(fn () => WorkflowDefinition::fromArray($gated, null))->toThrow(InvalidWorkflowDefinition::class, 'parallel sibling');
});

// ---- 2. consultations --------------------------------------------------------------------------

/** A run whose `ask` step (strategist, holds consult:ask) is running; returns [run, step, jwt]. */
function efAsker(object $t, string $key = 'ef-ask'): array
{
    efDefine('ef_ask', [efStep('ask')]);
    $run = efStart($t, 'ef_ask', $key);
    rvTick();
    $step = rvStep($run, 'ask');
    expect($step->status)->toBe('running');

    return [$run, $step, rvJwt($t, $step)];
}

function efConsult(string $jwt, array $body = [], string $key = 'c-1'): TestResponse
{
    return rvCall('POST', '/internal/v1/consultations', $jwt, $body + ['to_role' => 'researcher', 'question' => 'When is Newroz in 2027?'], $key);
}

function efAnswer(object $t, RunStep $child, string $answer = 'Newroz is on 2027-03-21.'): void
{
    rvComplete($t, $child, rvEnvelope(['answer' => $answer, 'sources' => [], 'confidence' => 'high']))->assertOk();
}

it('records a consultation, runs a bounded consulted child step and returns the answer to the asker', function (): void {
    config(['orbit.max_concurrent_steps' => 1]); // the asker holds the only slot
    [$run, $asker, $jwt] = efAsker($this);

    $created = efConsult($jwt, ['context_refs' => [['kind' => 'step', 'id' => $asker->id]]])->assertStatus(202);
    $id = $created->json('data.consultation.id');
    expect($created->json('data.consultation'))->toMatchArray(['status' => 'requested', 'to_role' => 'researcher']);

    $row = asOwner(fn () => Consultation::query()->findOrFail($id));
    $child = asOwner(fn () => RunStep::query()->findOrFail($row->consulted_step_id));
    expect([$row->from_role, $row->client_id, $child->status, $child->consultation_id, $child->role_key])->toBe(['strategist', $this->client->id, 'queued', $id, 'researcher']);

    // The pending read says so.
    rvCall('GET', "/internal/v1/consultations/{$id}", $jwt)->assertOk()->assertJsonPath('data.consultation.status', 'requested');

    // The child starts although the cap is full, with 3 turns, its own budget and the question.
    expect(rvTick()['started'])->toBe([$child->id]);
    $start = $this->agent->startFor($child->id);
    expect([$start->roleKey, $start->maxTurns, $start->maxBudgetUsd])->toBe(['researcher', 3, 0.5]);
    $pack = asOwner(fn () => ContextPack::query()->where('step_id', $child->id)->sole());
    expect($pack->content['untrusted']['trigger'])->toMatchArray(['kind' => 'consult', 'from_role' => 'strategist', 'question' => 'When is Newroz in 2027?'])
        ->and($pack->content['client']['id'])->toBe($this->client->id);

    efAnswer($this, rvStep($run, $child->key));
    $read = rvCall('GET', "/internal/v1/consultations/{$id}", $jwt)->assertOk()->json('data.consultation');
    expect($read)->toMatchArray(['status' => 'answered', 'answer' => 'Newroz is on 2027-03-21.', 'confidence' => 'high']);

    $row = asOwner(fn () => Consultation::query()->findOrFail($id));
    expect($row->status)->toBe('answered')
        ->and((string) $row->cost_usd)->not->toBe('0.000000');
    $events = asOwner(fn () => Event::query()->where('run_id', $run->id)->whereIn('type', ['consultation.requested', 'consultation.answered'])->orderBy('seq')->get());
    expect($events->map(fn ($e) => $e->type instanceof BackedEnum ? $e->type->value : $e->type)->all())->toBe(['consultation.requested', 'consultation.answered'])
        ->and($events[0]->payload)->not->toHaveKey('question')
        ->and($events[1]->payload['to_role'])->toBe('researcher');

    // The asker finishes; the consulted child does not hold the run open.
    rvComplete($this, rvStep($run, 'ask'), efOutput())->assertOk();
    expect(efRunOf($run)->status)->toBe('completed');
});

it('is idempotent, bounded to depth 1 and three per step, and private to the asking step', function (): void {
    [$run, $asker, $jwt] = efAsker($this);

    $first = efConsult($jwt)->assertStatus(202)->json('data.consultation.id');
    efConsult($jwt)->assertOk()->assertJsonPath('data.consultation.id', $first);
    efConsult($jwt, ['question' => 'A different question?'])->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    efConsult($jwt, [], 'c-2')->assertStatus(202);
    efConsult($jwt, [], 'c-3')->assertStatus(202);
    efConsult($jwt, [], 'c-4')->assertStatus(409)->assertJsonPath('error.code', 'consult_limit');
    expect(asOwner(fn () => Consultation::query()->count()))->toBe(3);

    // Not for oneself or a role that cannot be asked.
    efConsult($jwt, ['to_role' => 'strategist'], 'c-5')->assertStatus(422)->assertJsonPath('error.code', 'invalid_role');
    efConsult($jwt, ['to_role' => 'director'], 'c-6')->assertStatus(422)->assertJsonPath('error.code', 'invalid_role');

    // Another step's token cannot read it.
    efDefine('ef_other', [efStep('other')]);
    $other = efStart($this, 'ef_other', 'ef-other');
    rvTick();
    rvCall('GET', "/internal/v1/consultations/{$first}", rvJwt($this, rvStep($other, 'other')))->assertNotFound();
});

it('refuses a consultation from a consulted step, a step that is not running, and a token without the scope', function (): void {
    [$run, $asker, $jwt] = efAsker($this);
    $id = efConsult($jwt)->assertStatus(202)->json('data.consultation.id');
    rvTick();
    $child = rvStep($run, asOwner(fn () => RunStep::query()->where('consultation_id', $id)->value('key')));

    // The consulted step's token carries the ask definition's read scopes only (no consult:ask).
    rvCall('POST', '/internal/v1/consultations', rvJwt($this, $child), ['to_role' => 'writer', 'question' => 'Deeper?'], 'deep-1')->assertForbidden();

    rvComplete($this, $asker, efOutput())->assertOk();
    efConsult($jwt, [], 'late-1')->assertStatus(401);
});

it('ends a consultation as failed when the consulted step fails, and cancels with the run', function (): void {
    [$run, $asker, $jwt] = efAsker($this);
    $id = efConsult($jwt)->assertStatus(202)->json('data.consultation.id');
    rvTick();
    $child = asOwner(fn () => RunStep::query()->where('consultation_id', $id)->sole());

    // Invalid output fails the child.
    rvComplete($this, asOwner(fn () => RunStep::query()->findOrFail($child->id)), rvEnvelope(['wrong' => true]))->assertStatus(422);
    $read = rvCall('GET', "/internal/v1/consultations/{$id}", $jwt)->assertOk()->json('data.consultation');
    expect($read['status'])->toBe('failed')->and($read['child_step_status'])->toBe('failed')
        ->and(asOwner(fn () => Consultation::query()->findOrFail($id)->status))->toBe('failed');
});

it('shows consultations in the Interactions tab of both roles', function (): void {
    [$run, $asker, $jwt] = efAsker($this);
    $id = efConsult($jwt)->assertStatus(202)->json('data.consultation.id');
    rvTick();
    efAnswer($this, asOwner(fn () => RunStep::query()->where('consultation_id', $id)->sole()));

    $out = $this->actingAs($this->owner)->getJson('/api/v1/roles/strategist?tab=interactions')->assertOk()->json('data.data.consultations');
    expect($out)->toHaveCount(1)
        ->and($out[0])->toMatchArray(['id' => $id, 'direction' => 'out', 'other_role' => 'researcher', 'status' => 'answered', 'question' => 'When is Newroz in 2027?', 'answer' => 'Newroz is on 2027-03-21.', 'step_id' => $asker->id]);
    $in = $this->actingAs($this->owner)->getJson('/api/v1/roles/researcher?tab=interactions')->assertOk()->json('data.data.consultations');
    expect($in[0])->toMatchArray(['direction' => 'in', 'other_role' => 'strategist']);
});

it('isolates consultations by client with row-level security', function (): void {
    [$run, $asker, $jwt] = efAsker($this);
    $id = efConsult($jwt)->assertStatus(202)->json('data.consultation.id');
    $other = makeClient('Duhok Optics');

    $seen = app(DatabaseScope::class)->runAsClient(
        ClientId::fromString($other->id),
        fn () => Consultation::query()->count() + DB::table('consultations')->count(),
    );
    expect($seen)->toBe(0)
        ->and(asOwner(fn () => Consultation::query()->whereKey($id)->exists()))->toBeTrue();
});

it('runs a live consultation between two roles', function (): void {
    // @live: needs ANTHROPIC_API_KEY in the agent service and a running worker.
})->skip('@live: no Anthropic key in this environment; the consultation is covered with FakeAgentService above');

// ---- 3. revision rounds ------------------------------------------------------------------------

function efGated(int $rounds): void
{
    efDefine('ef_gate', [efStep('draft', 'strategist', [], ['gate' => 'approval:brief', 'revision_rounds' => $rounds])]);
}

function efDecide(object $t, string $decision, string $key): TestResponse
{
    $approval = asOwner(fn () => Approval::query()->where('status', 'pending')->sole());

    return test()->actingAs($t->owner)->postJson('/api/v1/approvals', ['approval_id' => $approval->id, 'decision' => $decision, 'note' => 'Again.', 'reason_code' => 'wrong_angle'], ['Idempotency-Key' => $key]);
}

it('takes the revision limit from the definition: three rounds allow two revisions, then a human', function (): void {
    efGated(3);
    $run = efStart($this, 'ef_gate');
    efFinish($this, $run, 'draft');

    efDecide($this, 'revise', 'r-1')->assertOk()->assertJsonPath('data.run_status', 'running');
    efFinish($this, $run, 'draft');
    efDecide($this, 'revise', 'r-2')->assertOk()->assertJsonPath('data.run_status', 'running');
    efFinish($this, $run, 'draft');
    $third = efDecide($this, 'revise', 'r-3')->assertOk();

    $blocked = rvStep($run, 'draft');
    expect($third->json('data.run_status'))->toBe('blocked')
        ->and([$blocked->attempt, $blocked->status])->toBe([4, 'blocked'])
        ->and(asOwner(fn () => Blocker::query()->where('step_id', $blocked->id)->sole())->detail)->toMatchArray(['revision_limit' => 2])
        ->and(asOwner(fn () => Event::query()->where('type', 'revision.started')->count()))->toBe(2);
    rvTick();
    expect(rvStep($run, 'draft')->status)->toBe('blocked');
});

it('defaults to two rounds and one round means the first revise goes to a human', function (): void {
    efGated(1);
    $run = efStart($this, 'ef_gate');
    efFinish($this, $run, 'draft');
    efDecide($this, 'revise', 'r-1')->assertOk()->assertJsonPath('data.run_status', 'blocked');
    expect(rvStep($run, 'draft')->status)->toBe('blocked');

    $default = efStep('d');
    expect(WorkflowDefinition::fromArray(['key' => 'ef_def', 'version' => 1, 'name' => 'x', 'budget_usd' => '5.00', 'requires_client' => true, 'steps' => [$default]], null)->steps[0]->revisionRounds)->toBe(2);
    foreach ([0, 6, '2'] as $bad) {
        expect(fn () => WorkflowDefinition::fromArray(['key' => 'ef_def', 'version' => 1, 'name' => 'x', 'budget_usd' => '5.00', 'requires_client' => true, 'steps' => [efStep('d', 'strategist', [], ['revision_rounds' => $bad])]], null))
            ->toThrow(InvalidWorkflowDefinition::class, 'revision_rounds');
    }
});

// ---- 4. per-client monthly budget blockers -----------------------------------------------------

it('blocks steps with reason budget when the client\'s month is spent, and the Director alert_list shows the blocker', function (): void {
    efFan();
    $run = efStart($this, 'ef_fan');
    efFinish($this, $run, 'intake'); // spends 0.10 USD (the fake report)
    asOwner(fn () => $this->client->update(['monthly_ai_budget_usd' => '1.00'])); // 0.10 spent + a 1.00 ceiling > 1.00

    $report = rvTick();
    expect($report['blocked'])->toHaveCount(3)
        ->and($report['started'])->toBe([])
        ->and(efStatuses($run, ['a', 'b', 'c']))->toBe(['blocked', 'blocked', 'blocked'])
        ->and(efRunOf($run)->status)->toBe('blocked');
    $blockers = asOwner(fn () => Blocker::query()->where('run_id', $run->id)->get());
    expect($blockers)->toHaveCount(3)
        ->and($blockers->pluck('reason_code')->unique()->all())->toBe(['budget'])
        ->and($blockers[0]->detail['scope'])->toBe('client_month')
        ->and(asOwner(fn () => Event::query()->where('run_id', $run->id)->where('type', 'step.blocked')->count()))->toBe(3);

    // The Director's alert_list returns them to the owner.
    directorFakes();
    $turnId = directorTurn($this->owner, 'Any alerts?', 'alert-turn')->assertCreated()->json('data.turn.id');
    $jwt = directorJwt(app(DirectorAgent::class), $turnId);
    $alerts = rvCall('GET', '/internal/v1/alerts', $jwt)->assertOk()->json('data.alerts');
    expect($alerts)->toHaveCount(3)
        ->and($alerts[0])->toMatchArray(['kind' => 'blocker', 'reason_code' => 'budget', 'client_id' => $this->client->id, 'run_id' => $run->id])
        ->and($alerts[0]['summary'])->toContain('monthly client budget');
});

it('lets a spent month block a consultation child too, visibly to the asker', function (): void {
    [$run, $asker, $jwt] = efAsker($this);
    asOwner(fn () => $this->client->update(['monthly_ai_budget_usd' => '1.20']));
    $id = efConsult($jwt)->assertStatus(202)->json('data.consultation.id');

    rvTick(); // the asker reserved 1.00; the 0.50 child does not fit
    $read = rvCall('GET', "/internal/v1/consultations/{$id}", $jwt)->assertOk()->json('data.consultation');
    expect($read['status'])->toBe('requested')
        ->and($read['child_step_status'])->toBe('blocked')
        ->and($read['blocker_reason'])->toBe('budget');
});

// ---- cancellation ------------------------------------------------------------------------------

it('cancels a consulted child with its run and interrupts both sessions', function (): void {
    [$run, $asker, $jwt] = efAsker($this);
    $id = efConsult($jwt)->assertStatus(202)->json('data.consultation.id');
    rvTick();

    app(CancelRun::class)->handle($run->id, "user:{$this->owner->id}", $this->owner->id);
    $child = asOwner(fn () => RunStep::query()->where('consultation_id', $id)->sole());
    expect($child->status)->toBe('cancelled')
        ->and(rvStep($run, 'ask')->status)->toBe('cancelled');
    Queue::assertPushed(InterruptAgentStep::class, 2);
    rvCall('GET', "/internal/v1/consultations/{$id}", $jwt)->assertStatus(401);
});
