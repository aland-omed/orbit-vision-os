<?php

declare(strict_types=1);

use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Infrastructure\RunStep;

beforeEach(function (): void {
    $this->client = makeClient('Client A');
    $this->run = makeRun($this->client);
    $this->step = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'research', 'role_key' => 'researcher', 'status' => 'running', 'started_at' => now()]));
});

function stepToken(object $t, ?string $stepId = null): string
{
    return app(IssueCapabilityToken::class)->handle(
        clientId: ClientId::fromString($t->client->id), roleKey: 'researcher', scopes: [CapabilityScope::ContextRead],
        runId: $t->run->id, stepId: $stepId ?? $t->step->id,
    );
}

it('records a heartbeat for the running step the token belongs to', function (): void {
    $this->withToken(stepToken($this))->postJson("/internal/v1/steps/{$this->step->id}/heartbeat")
        ->assertOk()->assertJsonPath('data.status', 'running');

    expect(asOwner(fn () => RunStep::query()->find($this->step->id)?->heartbeat_at))->not->toBeNull();
});

it('refuses a token issued for another step', function (): void {
    $other = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'assess', 'role_key' => 'strategist', 'status' => 'running']));

    $this->withToken(stepToken($this, $other->id))->postJson("/internal/v1/steps/{$this->step->id}/heartbeat")
        ->assertForbidden()->assertJsonPath('error.code', 'scope');
});

it('tells the agent to stop when the step is no longer running', function (): void {
    asOwner(fn () => RunStep::query()->whereKey($this->step->id)->update(['status' => 'interrupted']));

    $this->withToken(stepToken($this))->postJson("/internal/v1/steps/{$this->step->id}/heartbeat")
        ->assertStatus(409)->assertJsonPath('error.code', 'step_not_running');
});

it('requires a capability token', function (): void {
    $this->postJson("/internal/v1/steps/{$this->step->id}/heartbeat")->assertUnauthorized();
});

it('answers 409 for a step that is queued or blocked', function (string $status): void {
    asOwner(fn () => RunStep::query()->whereKey($this->step->id)->update(['status' => $status]));

    $this->withToken(stepToken($this))->postJson("/internal/v1/steps/{$this->step->id}/heartbeat")->assertStatus(409);
})->with(['queued', 'blocked']);
