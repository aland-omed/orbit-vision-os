<?php

declare(strict_types=1);

use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Shared\Contracts\ContractViolation;
use App\Modules\Shared\Contracts\StepFailPayload;
use App\Modules\Workflows\Application\CancelRun;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * POST /internal/v1/steps/{id}/fail (docs/API-CONTRACTS.md section C.1): the agent's report that a
 * session ended without a result. Same authentication, session rules and idempotency as /complete.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    app(LoadWorkflowDefinitions::class)->handle();
    $run = app(StartWorkflowRun::class)->handle('occasion_brief', makeClient('Fail Client'), ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], 'fail-run', 'system');
    app(StartReadySteps::class)->handle();
    $this->run = $run;
    $this->step = asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', 'discover')->sole());
});

/** The shape of `contracts/fixtures/step_fail.json` on the agent service branch, for this step's session. */
function sfBody(string $session, array $override = []): array
{
    return $override + [
        'reason' => 'max_budget',
        'detail' => 'error_max_budget_usd',
        'errors' => [],
        'spend_known' => true,
        'usage' => ['input_tokens' => 40210, 'output_tokens' => 5120, 'cache_read_input_tokens' => 12000, 'cache_creation_input_tokens' => 2400],
        'model_usage' => ['claude-sonnet-5-5' => ['inputTokens' => 40210, 'outputTokens' => 5120, 'cacheReadInputTokens' => 12000, 'cacheCreationInputTokens' => 2400, 'webSearchRequests' => 0, 'costUSD' => 4.0213]],
        'total_cost_usd_estimate' => 4.0213,
        'num_turns' => 18,
        'session_id' => $session,
    ];
}

function sfPost(object $t, array $body, ?string $jwt = null, ?string $stepId = null): TestResponse
{
    $stepId ??= $t->step->id;

    return test()->flushHeaders()->postJson("/internal/v1/steps/{$stepId}/fail", $body, [
        'Authorization' => 'Bearer '.config('orbit.service_token'),
        'X-Capability-Token' => $jwt ?? $t->agent->startFor($t->step->id)->capabilityToken,
    ]);
}

function sfStep(object $t): RunStep
{
    return asOwner(fn () => RunStep::query()->findOrFail($t->step->id));
}

it('records the costs, releases the reservation and fails the step with a readable budget blocker', function (): void {
    sfPost($this, sfBody((string) $this->step->session_id))->assertOk()->assertJsonPath('data', ['step_id' => $this->step->id, 'status' => 'failed']);

    $step = sfStep($this);
    $blocker = asOwner(fn () => Blocker::query()->where('step_id', $step->id)->sole());
    $event = asOwner(fn () => Event::query()->where('step_id', $step->id)->where('type', 'step.failed')->sole());
    expect([$step->status, $step->reservation_released_at !== null, $step->cost_usd])->toBe(['failed', true, '4.021300'])
        ->and([$blocker->reason_code, $blocker->detail['agent_reason'], $blocker->detail['detail']])->toBe(['budget', 'max_budget', 'error_max_budget_usd'])
        ->and($blocker->detail['message'])->toBe('The role reached its step budget before finishing.')
        ->and($event->payload['error_class'])->toBe('max_budget')
        ->and(asOwner(fn () => WorkflowRun::query()->findOrFail($this->run->id)->status))->toBe('blocked')
        ->and(asOwner(fn () => CostLedgerEntry::query()->where('step_id', $step->id)->count()))->toBe(1);
});

it('is idempotent per step and session', function (): void {
    $body = sfBody((string) $this->step->session_id);
    sfPost($this, $body)->assertOk();
    $counts = asOwner(fn () => [CostLedgerEntry::query()->count(), Event::query()->count(), Blocker::query()->count()]);
    sfPost($this, $body)->assertOk()->assertJsonPath('data.status', 'failed');
    expect(asOwner(fn () => [CostLedgerEntry::query()->count(), Event::query()->count(), Blocker::query()->count()]))->toBe($counts);
    // The same session reporting different costs is a conflict.
    sfPost($this, sfBody((string) $this->step->session_id, ['total_cost_usd_estimate' => 9.5, 'model_usage' => ['claude-sonnet-5-5' => ['costUSD' => 9.5]]]))->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
});

it('keeps the reservation open when the spend is unknown', function (): void {
    sfPost($this, sfBody((string) $this->step->session_id, ['reason' => 'execution_error', 'detail' => 'crashed', 'spend_known' => false, 'model_usage' => [], 'total_cost_usd_estimate' => 0, 'num_turns' => 0]))->assertOk();
    $step = sfStep($this);
    expect([$step->status, $step->reservation_released_at])->toBe(['failed', null])
        ->and(asOwner(fn () => CostLedgerEntry::query()->count()))->toBe(0);
});

it('follows the completion session rules', function (): void {
    // A different stored session: nothing recorded.
    sfPost($this, sfBody('someone-else'))->assertStatus(409)->assertJsonPath('error.code', 'session_mismatch');
    expect(asOwner(fn () => CostLedgerEntry::query()->count()))->toBe(0);

    // A starting step (no session stored yet) adopts the reporting session.
    asOwner(fn () => RunStep::query()->whereKey($this->step->id)->update(['session_id' => null]));
    sfPost($this, sfBody('adopted-session'))->assertOk();
    expect(sfStep($this)->session_id)->toBe('adopted-session');
});

it('records a cancelled attempt\'s costs and answers step_not_running', function (): void {
    app(CancelRun::class)->handle($this->run->id);
    sfPost($this, sfBody((string) $this->step->session_id))->assertStatus(409)->assertJsonPath('error.code', 'step_not_running');
    expect(sfStep($this)->status)->toBe('cancelled')->and(asOwner(fn () => CostLedgerEntry::query()->count()))->toBe(1);
});

it('authenticates like completion and refuses malformed bodies', function (): void {
    $session = (string) $this->step->session_id;
    test()->flushHeaders()->postJson("/internal/v1/steps/{$this->step->id}/fail", sfBody($session), ['Authorization' => 'Bearer '.config('orbit.service_token')])->assertUnauthorized();
    test()->flushHeaders()->postJson("/internal/v1/steps/{$this->step->id}/fail", sfBody($session))->assertUnauthorized();
    $assess = asOwner(fn () => RunStep::query()->where('run_id', $this->run->id)->where('key', 'assess')->sole());
    sfPost($this, sfBody($session), stepId: $assess->id)->assertForbidden()->assertJsonPath('error.code', 'scope');
    sfPost($this, sfBody($session, ['reason' => 'bored']))->assertStatus(422)->assertJsonPath('error.code', 'invalid_input');
    sfPost($this, sfBody($session, ['structured_output' => []]))->assertStatus(422);
    sfPost($this, sfBody($session, ['errors' => array_fill(0, 11, 'x')]))->assertStatus(422);
    expect(sfStep($this)->status)->toBe('running');
});

it('parses the step_fail contract shape', function (): void {
    $payload = StepFailPayload::fromArray(sfBody('s-1'));
    expect([$payload->reason, $payload->spendKnown, $payload->sessionId(), $payload->costs->numTurns, (string) $payload->costs->totalCostUsdEstimate])->toBe(['max_budget', true, 's-1', 18, '4.021300']);
    expect(fn () => StepFailPayload::fromArray(sfBody('s-1', ['spend_known' => 'yes'])))->toThrow(ContractViolation::class)
        ->and(fn () => StepFailPayload::fromArray(sfBody('s-1', ['detail' => str_repeat('d', 201)])))->toThrow(ContractViolation::class);
});

it('maps each failure reason to a readable blocker, never invalid_output', function (string $reason, string $blockerReason, string $message): void {
    sfPost($this, sfBody((string) $this->step->session_id, ['reason' => $reason, 'detail' => $reason]))->assertOk()->assertJsonPath('data.status', 'failed');
    $blocker = asOwner(fn () => Blocker::query()->where('step_id', $this->step->id)->sole());
    expect([$blocker->reason_code, $blocker->detail['message'], sfStep($this)->error['class']])->toBe([$blockerReason, $message, $reason])
        ->and(asOwner(fn () => Event::query()->where('step_id', $this->step->id)->where('type', 'step.failed')->sole()->payload['error_class']))->toBe($reason);
})->with([
    'deadline' => ['deadline', 'policy', 'The step ran past its time limit.'],
    'max_turns' => ['max_turns', 'policy', 'The role used all its turns without finishing.'],
    'execution_error' => ['execution_error', 'policy', 'The agent session failed with an error.'],
    'tools_unavailable' => ['tools_unavailable', 'policy', 'The tools the role needs were not available.'],
]);

it('records only, and never touches a running step, for shutdown, agent_restart, heartbeat_stop and interrupted', function (string $reason, bool $spendKnown): void {
    $body = sfBody((string) $this->step->session_id, ['reason' => $reason, 'detail' => 'stopped'] + ($spendKnown ? [] : ['spend_known' => false, 'model_usage' => [], 'total_cost_usd_estimate' => 0]));
    sfPost($this, $body)->assertOk()->assertJsonPath('data', ['step_id' => $this->step->id, 'status' => 'recorded']);

    $step = sfStep($this);
    expect([$step->status, $step->attempt, $step->error])->toBe(['running', 1, null])
        ->and($step->reservation_released_at !== null)->toBe($spendKnown)
        ->and(asOwner(fn () => CostLedgerEntry::query()->where('step_id', $step->id)->count()))->toBe($spendKnown ? 1 : 0)
        ->and(asOwner(fn () => [Blocker::query()->count(), RunStep::query()->where('run_id', $this->run->id)->where('key', 'discover')->count()]))->toBe([0, 1])
        ->and(asOwner(fn () => Event::query()->where('step_id', $step->id)->whereIn('type', ['step.failed', 'step.recovered', 'step.blocked'])->count()))->toBe(0);
    // A replay answers the same and records nothing twice.
    sfPost($this, $body)->assertOk()->assertJsonPath('data.status', 'recorded');
    expect(asOwner(fn () => CostLedgerEntry::query()->count()))->toBe($spendKnown ? 1 : 0);
})->with([
    'shutdown, spend known' => ['shutdown', true],
    'agent_restart, spend unknown' => ['agent_restart', false],
    'heartbeat_stop' => ['heartbeat_stop', true],
    'interrupted' => ['interrupted', true],
]);

it('answers a step that is no longer running by reason', function (): void {
    app(CancelRun::class)->handle($this->run->id);
    $session = (string) $this->step->session_id;
    // Already decided by whoever stopped it: spend recorded, 409.
    sfPost($this, sfBody($session, ['reason' => 'interrupted', 'detail' => 'aborted']))->assertStatus(409)->assertJsonPath('error.code', 'step_not_running');
    sfPost($this, sfBody($session, ['reason' => 'heartbeat_stop', 'detail' => 'step_not_running']))->assertStatus(409)->assertJsonPath('error.code', 'step_not_running');
    // Recovery's: recorded whatever the state (agent_restart arrives after recovery acted).
    sfPost($this, sfBody($session, ['reason' => 'agent_restart', 'detail' => 'restart', 'spend_known' => false, 'model_usage' => [], 'total_cost_usd_estimate' => 0]))->assertOk()->assertJsonPath('data.status', 'recorded');
    expect(sfStep($this)->status)->toBe('cancelled')
        ->and(asOwner(fn () => CostLedgerEntry::query()->where('step_id', $this->step->id)->count()))->toBe(1);
});
