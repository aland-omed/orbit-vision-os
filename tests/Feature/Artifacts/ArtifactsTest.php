<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Application\SubmitArtifact;
use App\Modules\Artifacts\Domain\ArtifactRefused;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\CancelRun;
use App\Modules\Workflows\Infrastructure\Handoff;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * p1.roles_v0, Artifacts: artifact_write and artifact_read under scope and RLS, the role steps'
 * approval_request (submit), and the lifecycle with the W2 approval gate: draft, pending_approval,
 * then approved or rejected by the owner's decision; a rejected artifact stays rejected.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    rvLoad();
    $this->client = makeClient('Artifact Client');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->run = rvRun($this->client);
    rvTick();
    $this->discover = rvStep($this->run, 'discover');
    $this->jwt = rvJwt($this, $this->discover);
});

function afWrite(string $jwt, array $override = [], string $key = 'write-1'): TestResponse
{
    return rvCall('POST', '/internal/v1/artifacts', $jwt, array_replace(['kind' => 'research_memo', 'title' => 'Fixture memo', 'content' => ['findings' => [], 'empty' => new stdClass]], $override), $key);
}

function afRow(string $id): Artifact
{
    return asOwner(fn () => Artifact::query()->findOrFail($id));
}

/** Discover writes its memo and completes; assess starts. Returns [memo id, assess step]. */
function afToAssess(object $t): array
{
    $memo = afWrite($t->jwt)->assertCreated()->json('data.artifact.id');
    rvComplete($t, $t->discover, rvEnvelope(rvDiscover($memo), [['kind' => 'artifact', 'id' => $memo]]))->assertOk();
    rvTick();

    return [$memo, rvStep($t->run, 'assess')];
}

/** Assess writes and submits its strategy, then completes at the brief gate. Returns [strategy id, approval]. */
function afToGate(object $t, RunStep $assess, ?string $parent = null, string $key = 'strategy-1'): array
{
    $jwt = rvJwt($t, $assess);
    $strategy = afWrite($jwt, ['kind' => 'strategy', 'title' => 'Fixture brief', 'content' => ['recommendations' => []]] + ($parent === null ? [] : ['parent_id' => $parent]), $key)->assertCreated()->json('data.artifact.id');
    rvCall('POST', "/internal/v1/artifacts/{$strategy}/submit", $jwt, ['note' => 'For the owner.'])->assertOk()
        ->assertJsonPath('data', ['artifact_id' => $strategy, 'status' => 'draft', 'submitted' => true, 'gate_kind' => 'brief']);
    rvComplete($t, $assess, rvEnvelope(rvAssess($strategy), [['kind' => 'artifact', 'id' => $strategy]]))->assertOk();

    return [$strategy, asOwner(fn () => Approval::query()->where('step_id', $assess->id)->sole())];
}

function afDecide(object $t, Approval $approval, string $decision, string $key): TestResponse
{
    $body = ['approval_id' => $approval->id, 'decision' => $decision, 'note' => $decision === 'approve' ? null : 'Fixture note.', 'reason_code' => $decision === 'approve' ? null : 'weak_evidence'];

    return test()->actingAs($t->owner)->postJson('/api/v1/approvals', $body, ['Idempotency-Key' => $key]);
}

it('writes a draft version under the token\'s client, run and step, records artifact.created, idempotently', function (): void {
    $res = afWrite($this->jwt)->assertCreated();
    $artifact = $res->json('data.artifact');
    $row = afRow($artifact['id']);

    expect([$row->client_id, $row->run_id, $row->step_id, $row->role_key, $row->kind, $row->status, $row->version, $row->parent_id])
        ->toBe([$this->client->id, $this->run->id, $this->discover->id, 'researcher', 'research_memo', 'draft', 1, null])
        ->and($artifact)->not->toHaveKey('content')
        ->and($artifact['lineage_id'])->toBe($row->lineage_id);
    $event = asOwner(fn () => Event::query()->where('type', 'artifact.created')->sole());
    expect([$event->payload, $event->step_id, $event->role_key, $event->actor])
        ->toEqual([['artifact_id' => $row->id, 'kind' => 'research_memo', 'version' => 1, 'lineage_id' => $row->lineage_id], $this->discover->id, 'researcher', 'role:researcher']);

    afWrite($this->jwt)->assertOk()->assertJsonPath('data.artifact.id', $row->id);
    afWrite($this->jwt, ['title' => 'Another title'])->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    expect(asOwner(fn () => Artifact::query()->count()))->toBe(1);

    // The content comes back as written, `{}` kept an object.
    // artifact_read (a reader token of the same client: W2 v2's discover token writes but does not read).
    $reader = tokenFor($this->client, [CapabilityScope::ContextRead, CapabilityScope::ArtifactRead], 'strategist');
    $read = rvCall('GET', "/internal/v1/artifacts/{$row->id}", $reader)->assertOk();
    expect($read->json('data.artifact.content'))->toEqual(['findings' => [], 'empty' => []])
        ->and($read->getContent())->toContain('"empty":{}');
    rvCall('GET', "/internal/v1/artifacts?run_id={$this->run->id}&kind=research_memo", $reader)->assertOk()->assertJsonCount(1, 'data.artifacts');
    rvCall('GET', "/internal/v1/artifacts?run_id={$this->run->id}&kind=strategy", $reader)->assertOk()->assertJsonCount(0, 'data.artifacts');
});

it('refuses kinds outside the role, bad bodies, tokens without the scope and tokens without a step', function (): void {
    afWrite($this->jwt, ['kind' => 'strategy'])->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    afWrite($this->jwt, ['kind' => 'poem'], 'k2')->assertUnprocessable();
    afWrite($this->jwt, ['content' => ['a', 'b']], 'k3')->assertUnprocessable();
    afWrite($this->jwt, ['content' => 'text'], 'k4')->assertUnprocessable();
    afWrite($this->jwt, ['content' => ['blob' => str_repeat('x', 210_000)]], 'k5')->assertUnprocessable();
    afWrite($this->jwt, ['owner' => 'me'], 'k6')->assertUnprocessable();
    rvCall('POST', '/internal/v1/artifacts', $this->jwt, ['kind' => 'research_memo', 'title' => 't', 'content' => ['a' => 1]])->assertUnprocessable();

    $readOnly = tokenFor($this->client, [CapabilityScope::ContextRead, CapabilityScope::ArtifactRead], 'researcher');
    afWrite($readOnly, [], 'k7')->assertForbidden()->assertJsonPath('error.code', 'scope');
    $noStep = tokenFor($this->client, [CapabilityScope::ContextRead, CapabilityScope::ArtifactWrite], 'researcher');
    afWrite($noStep, [], 'k8')->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    expect(asOwner(fn () => Artifact::query()->count()))->toBe(0);
});

it('isolates artifacts by client under RLS for reads, lists and parents', function (): void {
    $id = afWrite($this->jwt)->assertCreated()->json('data.artifact.id');
    $other = makeClient('Other Artifact Client');
    $otherRun = rvRun($other, 'rv-other');
    rvTick();
    $otherJwt = rvJwt($this, rvStep($otherRun, 'discover'));

    // The other client's discover token may write but not read (W2 v2 scopes); a reader token of that client sees nothing.
    rvCall('GET', "/internal/v1/artifacts/{$id}", $otherJwt)->assertForbidden()->assertJsonPath('error.code', 'scope');
    $otherReader = tokenFor($other, [CapabilityScope::ContextRead, CapabilityScope::ArtifactRead], 'strategist');
    rvCall('GET', "/internal/v1/artifacts/{$id}", $otherReader)->assertNotFound();
    rvCall('GET', '/internal/v1/artifacts', $otherReader)->assertOk()->assertJsonPath('data.artifacts', []);
    $ownReader = tokenFor($this->client, [CapabilityScope::ContextRead, CapabilityScope::ArtifactRead], 'strategist');
    rvCall('GET', "/internal/v1/artifacts/{$id}", $ownReader)->assertOk();
    afWrite($otherJwt, ['parent_id' => $id], 'parent')->assertNotFound();
    expect(app(DatabaseScope::class)->runAsClient(ClientId::fromString($other->id), fn () => Artifact::query()->withoutGlobalScopes()->count()))->toBe(0);
    // A row for another client's step is refused by the step trigger.
    expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::table('artifacts')->insert([
        'id' => (string) Str::uuid7(), 'client_id' => $other->id, 'run_id' => $this->run->id, 'step_id' => $this->discover->id,
        'role_key' => 'researcher', 'kind' => 'research_memo', 'title' => 't', 'content' => '{}', 'content_hash' => hash('sha256', '{}'),
        'version' => 1, 'lineage_id' => (string) Str::uuid7(), 'idempotency_key' => hash('sha256', 'a'), 'request_hash' => hash('sha256', 'a'),
    ]))))->toThrow(QueryException::class, 'does not match the step');
});

it('runs the lifecycle with the approval gate: draft, pending_approval, approved', function (): void {
    [$memo, $assess] = afToAssess($this);
    $handoff = asOwner(fn () => Handoff::query()->where('from_step_id', $this->discover->id)->sole());
    expect($handoff->artifact_ids)->toBe([$memo]);

    // The Strategist reads the memo with its own token.
    $strategistJwt = rvJwt($this, $assess);
    rvCall('GET', "/internal/v1/artifacts/{$memo}", $strategistJwt)->assertOk()->assertJsonPath('data.artifact.kind', 'research_memo');
    // It cannot submit the Researcher's artifact, and discover had no gate to submit to.
    rvCall('POST', "/internal/v1/artifacts/{$memo}/submit", $strategistJwt)->assertForbidden()->assertJsonPath('error.code', 'scope');

    [$strategy, $approval] = afToGate($this, $assess);
    expect([afRow($strategy)->status, afRow($strategy)->approval_id, afRow($memo)->status])->toBe(['pending_approval', $approval->id, 'draft']);
    $requested = asOwner(fn () => Event::query()->where('type', 'approval.requested')->sole());
    expect($requested->payload['artifact_ids'])->toBe([$strategy]);

    afDecide($this, $approval, 'approve', 'approve-1')->assertOk()->assertJsonPath('data.run_outcome', 'approved');
    $row = afRow($strategy);
    expect([$row->status, $row->decided_at !== null, afRow($memo)->status])->toBe(['approved', true, 'draft'])
        ->and(asOwner(fn () => WorkflowRun::query()->findOrFail($this->run->id)->status))->toBe('completed');
});

it('rejects: the artifact becomes rejected and stays rejected', function (): void {
    [, $assess] = afToAssess($this);
    [$strategy, $approval] = afToGate($this, $assess);

    afDecide($this, $approval, 'reject', 'reject-1')->assertOk()->assertJsonPath('data.run_outcome', 'rejected');
    expect(afRow($strategy)->status)->toBe('rejected');
    foreach (["update artifacts set status = 'approved' where id = ?", "update artifacts set status = 'draft' where id = ?", "update artifacts set title = 'edited' where id = ?"] as $sql) {
        expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::update($sql, [$strategy]))))->toThrow(QueryException::class, 'never changes again');
    }
    expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::delete('delete from artifacts where id = ?', [$strategy]))))->toThrow(QueryException::class, 'permission denied');
    // A replayed decision changes nothing.
    afDecide($this, $approval, 'reject', 'reject-1')->assertOk();
    expect(afRow($strategy)->status)->toBe('rejected');
});

it('revises: the decided version is rejected and the next attempt writes version 2 of the same lineage', function (): void {
    [, $assess] = afToAssess($this);
    [$strategy, $approval] = afToGate($this, $assess);

    $next = afDecide($this, $approval, 'revise', 'revise-1')->assertOk()->json('data.next_step_id');
    expect(afRow($strategy)->status)->toBe('rejected');
    rvTick();
    $retry = asOwner(fn () => RunStep::query()->findOrFail($next));
    expect($retry->prompt_version)->toBe('strategist@1');
    [$second, $secondApproval] = afToGate($this, $retry, parent: $strategy, key: 'strategy-2');

    $row = afRow($second);
    expect([$row->version, $row->lineage_id, $row->parent_id, $row->status, $row->approval_id])->toBe([2, afRow($strategy)->lineage_id, $strategy, 'pending_approval', $secondApproval->id])
        ->and(asOwner(fn () => Event::query()->where('type', 'artifact.versioned')->sole()->payload['version']))->toBe(2);
    afDecide($this, $secondApproval, 'approve', 'approve-2')->assertOk();
    expect([afRow($strategy)->status, afRow($second)->status])->toBe(['rejected', 'approved']);
});

it('puts every draft of a gated step under the approval when it submitted none, and only the submitted ones otherwise', function (): void {
    [, $assess] = afToAssess($this);
    $jwt = rvJwt($this, $assess);
    $a = afWrite($jwt, ['kind' => 'strategy', 'title' => 'A'], 'a')->json('data.artifact.id');
    $b = afWrite($jwt, ['kind' => 'strategy', 'title' => 'B'], 'b')->json('data.artifact.id');
    rvComplete($this, $assess, rvEnvelope(rvAssess($a)))->assertOk();
    expect([afRow($a)->status, afRow($b)->status])->toBe(['pending_approval', 'pending_approval']);

    // A second run: submitting one leaves the other a draft.
    $run = rvRun($this->client, 'rv-run-2');
    rvTick();
    $discover = rvStep($run, 'discover');
    rvComplete($this, $discover, rvEnvelope(rvDiscover()))->assertOk();
    rvTick();
    $assess2 = rvStep($run, 'assess');
    $jwt2 = rvJwt($this, $assess2);
    $c = afWrite($jwt2, ['kind' => 'strategy', 'title' => 'C'], 'c')->json('data.artifact.id');
    $d = afWrite($jwt2, ['kind' => 'strategy', 'title' => 'D'], 'd')->json('data.artifact.id');
    rvCall('POST', "/internal/v1/artifacts/{$c}/submit", $jwt2)->assertOk();
    rvCall('POST', "/internal/v1/artifacts/{$c}/submit", $jwt2)->assertOk(); // repeating changes nothing
    rvComplete($this, $assess2, rvEnvelope(rvAssess($c)))->assertOk();
    expect([afRow($c)->status, afRow($d)->status])->toBe(['pending_approval', 'draft']);
});

it('refuses a submit without the scope, without a gate, or after the step ended', function (): void {
    $memo = afWrite($this->jwt, [], 'memo-early')->json('data.artifact.id');
    // The Researcher's token has no approval:request scope; a token that has it gets no_approval_gate on discover.
    rvCall('POST', "/internal/v1/artifacts/{$memo}/submit", $this->jwt)->assertForbidden()->assertJsonPath('error.code', 'scope');
    $claims = asOwner(fn () => CapabilityToken::query()->where('step_id', $this->discover->id)->sole());
    expect($claims->scopes)->not->toContain('approval:request');
    // The action itself refuses a step without an approval gate (no W2 token can reach it today).
    $discoverClaims = new CapabilityClaims('jti-test', ClientId::fromString($this->client->id), 'researcher', [], $this->run->id, $this->discover->id, '0', time() + 60);
    expect(fn () => app(DatabaseScope::class)->runAsClient(ClientId::fromString($this->client->id), fn () => app(SubmitArtifact::class)->handle($discoverClaims, $memo)))
        ->toThrow(ArtifactRefused::class, 'no approval gate');
    expect(afRow($memo)->submitted_at)->toBeNull();

    [, $assess] = afToAssess($this);
    [$strategy] = afToGate($this, $assess);
    // The step completed: its token is revoked.
    rvCall('POST', "/internal/v1/artifacts/{$strategy}/submit", rvJwt($this, $assess))->assertUnauthorized();
});

it('returns pending artifacts to draft when the run is cancelled and its approval withdrawn', function (): void {
    [, $assess] = afToAssess($this);
    [$strategy, $approval] = afToGate($this, $assess);

    app(CancelRun::class)->handle($this->run->id, "user:{$this->owner->id}", $this->owner->id, 'test');
    expect([afRow($strategy)->status, asOwner(fn () => Approval::query()->findOrFail($approval->id)->status)])->toBe(['draft', 'cancelled']);
});
