<?php

declare(strict_types=1);

use App\Modules\Shared\Contracts\StepStartPayload;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Domain\AgentService\AgentTestMode;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\HttpAgentService;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * A `dependency_missing` start answer from the agent service: nothing started, so the step is
 * blocked in labelled test mode with the reason, and its reservation released (rule 8).
 */

it('blocks the step in test mode with the missing dependency, and releases the reservation', function (): void {
    Queue::fake();
    $agent = fakeAgent();
    $agent->onStart = 'dependency_missing';
    app(LoadWorkflowDefinitions::class)->handle();
    $run = app(StartWorkflowRun::class)->handle('occasion_brief', makeClient('Dep Client'), ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], 'dep-run', 'system');

    expect(app(StartReadySteps::class)->handle()['blocked'])->toHaveCount(1);
    $step = asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', 'discover')->sole());
    $blocker = asOwner(fn () => Blocker::query()->where('step_id', $step->id)->sole());
    expect([$step->status, $step->reservation_released_at !== null, $blocker->reason_code])->toBe(['blocked', true, 'policy'])
        ->and($blocker->detail)->toMatchArray(['test_mode' => true, 'reason' => 'dependency_missing', 'dependency' => 'session_store']);
});

it('reads dependency_missing from the agent service as test mode, whatever the status', function (int $status): void {
    Http::fake(['*' => Http::response(['ok' => false, 'error' => ['code' => 'dependency_missing', 'message' => 'no session store', 'dependency' => 'session_store']], $status)]);
    $payload = StepStartPayload::fromArray(contractFixture('step_start'));
    try {
        (new HttpAgentService('http://agent.test', 'token', 2))->startStep($payload, 'step:x:start:1');
        $this->fail('expected test mode');
    } catch (AgentTestMode $e) {
        expect([$e->reason, $e->dependency])->toBe([AgentTestMode::DEPENDENCY_MISSING, 'session_store']);
    }
})->with([409, 503]);

it('reads the agent\'s test_mode reason, policy_unavailable included, into the blocker', function (?string $reason, string $expected): void {
    Http::fake(['*' => Http::response(['ok' => false, 'error' => array_filter(['code' => 'test_mode', 'message' => 'm', 'reason' => $reason])], 409)]);
    try {
        (new HttpAgentService('http://agent.test', 'token', 2))->startStep(StepStartPayload::fromArray(contractFixture('step_start')), 'step:x:start:1');
        $this->fail('expected test mode');
    } catch (AgentTestMode $e) {
        expect([$e->reason, $e->detail()['reason'], $e->detail()['test_mode']])->toBe([$expected, $expected, true]);
    }
})->with([
    'policy unavailable' => ['policy_unavailable', 'policy_unavailable'],
    'no key' => ['no_anthropic_key', 'no_anthropic_key'],
    'no reason' => [null, 'no_anthropic_key'],
    'unknown reason' => ['something_else', 'no_anthropic_key'],
]);
