<?php

declare(strict_types=1);

use App\Modules\Approvals\Application\DecideApproval;
use App\Modules\Approvals\Application\OpenApproval;
use App\Modules\Approvals\Domain\ApprovalDecision;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Application\SetClientAiPaused;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Workflows\Application\CancelRun;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\PauseRunningSteps;
use App\Modules\Workflows\Application\ResumePausedSteps;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\ApplyAiPause;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\InterruptAgentStep;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * Regression tests for the security review of phase-1/director-approval-backend, engine side:
 * M2 (client pause stops running steps), M4 (no agent free text in events), L1 (lock order of a
 * decision and a cancellation), L2 (reject withdraws the run's other approvals).
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    app(LoadWorkflowDefinitions::class)->handle();
    $this->client = makeClient('Engine Review');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->run = app(StartWorkflowRun::class)->handle('occasion_brief', $this->client, ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], 'engine-review', 'system');
    app(StartReadySteps::class)->handle();
    $this->step = asOwner(fn () => RunStep::query()->where('run_id', $this->run->id)->where('key', 'discover')->sole());
});

function erApply(bool $paused, string $clientId): void
{
    (new ApplyAiPause($paused, $clientId))->handle(app(PauseRunningSteps::class), app(ResumePausedSteps::class));
}

function erStep(object $t): RunStep
{
    return asOwner(fn () => RunStep::query()->findOrFail($t->step->id));
}

describe('M2: a client pause stops that client\'s running steps', function (): void {
    it('answers the heartbeat with 409 paused', function (): void {
        app(SetClientAiPaused::class)->handle($this->client->id, true, $this->owner);
        test()->flushHeaders()->withToken($this->agent->startFor($this->step->id)->capabilityToken)
            ->postJson("/internal/v1/steps/{$this->step->id}/heartbeat")->assertStatus(409)->assertJsonPath('error.code', 'paused');
    });

    it('blocks, revokes and interrupts the client\'s running steps, and resume re-queues them', function (): void {
        $other = makeClient('Other');
        $otherRun = app(StartWorkflowRun::class)->handle('occasion_brief', $other, ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], 'engine-review-2', 'system');
        app(StartReadySteps::class)->handle();

        app(SetClientAiPaused::class)->handle($this->client->id, true, $this->owner);
        Queue::assertPushed(ApplyAiPause::class, fn (ApplyAiPause $job) => $job->paused && $job->clientId === $this->client->id);
        erApply(true, $this->client->id);

        $blocker = asOwner(fn () => Blocker::query()->where('step_id', $this->step->id)->sole());
        expect([erStep($this)->status, $blocker->reason_code, $blocker->detail['reason']])->toBe(['blocked', 'paused', 'client_paused'])
            ->and(asOwner(fn () => CapabilityToken::query()->where('step_id', $this->step->id)->whereNull('revoked_at')->count()))->toBe(0)
            ->and(asOwner(fn () => RunStep::query()->where('run_id', $otherRun->id)->where('key', 'discover')->sole()->status))->toBe('running');
        Queue::assertPushed(InterruptAgentStep::class, fn (InterruptAgentStep $job) => $job->stepId === $this->step->id);

        // While all AI is paused, a client resume re-queues nothing; after the global resume it does.
        asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));
        app(SetClientAiPaused::class)->handle($this->client->id, false, $this->owner);
        erApply(false, $this->client->id);
        expect(erStep($this)->status)->toBe('blocked');
        asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => false]]));
        erApply(false, $this->client->id);
        expect(erStep($this)->status)->toBe('queued');
    });

    it('keeps a still-paused client blocked on the global resume', function (): void {
        app(SetClientAiPaused::class)->handle($this->client->id, true, $this->owner);
        erApply(true, $this->client->id);
        expect(app(ResumePausedSteps::class)->handle())->toBe([])
            ->and(erStep($this)->status)->toBe('blocked');
    });
});

it('M4: no agent text from /fail reaches an event, whatever the reason', function (): void {
    $post = fn (string $reason) => test()->flushHeaders()->postJson("/internal/v1/steps/{$this->step->id}/fail", [
        'reason' => $reason, 'detail' => 'secret detail from the agent', 'errors' => ['secret error text'], 'spend_known' => false,
        'usage' => [], 'model_usage' => [], 'total_cost_usd_estimate' => 0, 'num_turns' => 4, 'session_id' => (string) $this->step->session_id,
    ], ['Authorization' => 'Bearer '.config('orbit.service_token'), 'X-Capability-Token' => $this->agent->startFor($this->step->id)->capabilityToken]);

    $post('shutdown')->assertOk();
    $post('execution_error')->assertOk()->assertJsonPath('data.status', 'failed');
    expect(asOwner(fn () => Event::query()->get()->contains(fn (Event $e) => str_contains((string) json_encode($e->payload).$e->summary, 'secret'))))->toBeFalse()
        ->and(erStep($this)->error['detail'])->toBe('secret detail from the agent')
        ->and(asOwner(fn () => Blocker::query()->where('step_id', $this->step->id)->sole()->detail['errors']))->toBe(['secret error text']);
});

describe('approval decisions', function (): void {
    beforeEach(function (): void {
        // Two owed approvals in one run, so a reject has another to withdraw.
        $this->decided = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'gate_a', 'role_key' => 'strategist', 'status' => 'completed', 'awaiting_approval_kind' => 'brief']));
        $this->other = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'extra', 'role_key' => 'strategist', 'status' => 'completed', 'awaiting_approval_kind' => 'plan']));
        $this->approval = asOwner(fn () => app(OpenApproval::class)->handle($this->decided, 'brief')[0]);
        $this->otherApproval = asOwner(fn () => app(OpenApproval::class)->handle($this->other, 'plan')[0]);
    });

    it('L1: locks steps, then the run, then the approval, the order CancelRun uses', function (): void {
        $order = function (callable $action): array {
            $locks = [];
            DB::listen(function (QueryExecuted $q) use (&$locks): void {
                if (str_contains($q->sql, 'for update') && preg_match('/from "?(run_steps|workflow_runs|approvals)"?/', $q->sql, $m) === 1) {
                    $locks[] = $m[1];
                }
            });
            asOwner($action);

            return array_values(array_unique($locks));
        };
        $decision = $order(fn () => app(DecideApproval::class)->handle($this->approval->id, $this->owner, ApprovalDecision::Approve, null, null, 'l1'));
        expect($decision)->toBe(['run_steps', 'workflow_runs', 'approvals']);
        $cancel = $order(fn () => app(CancelRun::class)->handle($this->run->id));
        expect(array_slice($cancel, 0, 2))->toBe(['run_steps', 'workflow_runs']);
    });

    it('L2: a rejection withdraws the run\'s other pending approvals', function (): void {
        asOwner(fn () => app(DecideApproval::class)->handle($this->approval->id, $this->owner, ApprovalDecision::Reject, 'No.', 'not_needed', 'l2'));
        expect(asOwner(fn () => Approval::query()->findOrFail($this->otherApproval->id)->status))->toBe('cancelled')
            ->and(asOwner(fn () => WorkflowRun::query()->findOrFail($this->run->id)->outcome))->toBe('rejected')
            ->and(asOwner(fn () => Approval::query()->where('run_id', $this->run->id)->where('status', 'pending')->count()))->toBe(0);
    });
});
