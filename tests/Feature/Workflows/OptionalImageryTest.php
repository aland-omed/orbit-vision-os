<?php

declare(strict_types=1);

use App\Modules\Costs\Domain\Usd;
use App\Modules\Policy\Application\EnforceStepBudget;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Policy\Infrastructure\ExecutionReservation;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Workflows\Application\BlockStep;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\ResumeOptionalImagery;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    app(LoadWorkflowDefinitions::class)->handle();
    $this->client = makeClient('Optional imagery fixture');
    config(['orbit.execution_mode' => 'subscription_only', 'orbit.native_subscriptions_enabled' => true, 'orbit.billing.providers.openai' => false]);
});

/** Labelled persisted upstream completion; no real provider data or calls. */
function oiReady(object $test, string $kind = 'graphic'): array
{
    $run = app(StartWorkflowRun::class)->handle($kind, $test->client, ['kind' => 'test'], (string) Str::uuid7());

    return asOwner(function () use ($run, $kind): array {
        $upstream = RunStep::query()->where('run_id', $run->id)->where('key', $kind === 'graphic' ? 'design_spec' : 'plan')->sole();
        DB::table('run_steps')->where('id', $upstream->id)->update(['status' => 'completed', 'output' => json_encode(['output' => new stdClass, 'open_questions' => []]), 'finished_at' => now()]);
        $image = RunStep::query()->where('run_id', $run->id)->where('key', 'imagery')->sole();
        DB::table('run_steps')->where('id', $image->id)->update(['status' => 'queued']);

        return [$run, $image->refresh()];
    });
}

it('admits the unavailable optional branch with zero image liability, token and payload', function (string $kind): void {
    [$run, $image] = oiReady($this, $kind);
    $report = app(StartReadySteps::class)->handle();
    expect($report['started'])->toContain($image->id);
    $payload = $this->agent->startFor($image->id);
    expect($payload->imageBudgetUsd)->toBe(0.0)->and($payload->brief)->toContain('Image generation is unavailable');
    asOwner(function () use ($image, $payload): void {
        $row = $image->fresh();
        expect($row->image_budget_usd)->toBe('0.000000')
            ->and(CapabilityToken::query()->where('step_id', $image->id)->sole()->image_budget_usd)->toBe('0.0000')
            ->and(ExecutionReservation::query()->where('step_id', $image->id)->sole()->ceiling_usd)->toBe(number_format($payload->maxBudgetUsd, 6, '.', ''));
        // Duplicate admission cannot reserve or start it twice.
        expect(app(EnforceStepBudget::class)->startIfWithinBudget($row, Usd::of((string) $payload->maxBudgetUsd), Usd::of('2.00')))->toBeTrue()
            ->and(ExecutionReservation::query()->where('step_id', $image->id)->count())->toBe(1);
    });
    $this->postJson('/internal/v1/images/authorize', [
        'operation' => 'image.generate', 'model' => 'gpt-image-2.5-flare', 'size' => '1024x1024', 'quality' => 'medium',
        'background' => 'auto', 'n' => 1, 'prompt_chars' => 20,
    ], ['Authorization' => 'Bearer '.$payload->capabilityToken])->assertStatus(409)->assertJsonPath('error.code', 'not_configured');
    $this->postJson("/internal/v1/steps/{$image->id}/complete", [
        'structured_output' => ['summary_for_next_role' => 'Image generation unavailable; use the unchanged valid spec.',
            'output' => ['design_spec_artifact_id' => null, 'image_status' => 'not_configured', 'candidates' => [], 'chosen_asset_id' => null, 'usd_estimate_total' => '0.00'],
            'evidence' => [], 'confidence' => 'high', 'open_questions' => [], 'requests' => []],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5], 'model_usage' => ['claude-sonnet-5-5' => ['inputTokens' => 10, 'outputTokens' => 5, 'costUSD' => 0.1]],
        'total_cost_usd_estimate' => 0.1, 'num_turns' => 1,
        'session_id' => asOwner(fn () => $image->fresh()->session_id),
    ], ['Authorization' => 'Bearer '.config('orbit.service_token'), 'X-Capability-Token' => $payload->capabilityToken])->assertOk();
    app(StartReadySteps::class)->handle();
    expect(asOwner(fn () => $image->fresh()->output['output']['image_status']))->toBe('not_configured')
        ->and(asOwner(fn () => DB::table('generated_images')->where('run_id', $run->id)->count()))->toBe(0)
        ->and(asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', $kind === 'graphic' ? 'compose' : 'cover')->sole()->status))->toBe('running');
})->with(['graphic', 'carousel']);

it('keeps image-required and unknown steps behind the provider gate', function (): void {
    [$run] = oiReady($this);
    $required = asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', 'compose')->sole());
    asOwner(fn () => DB::table('run_steps')->where('id', $required->id)->update(['status' => 'queued']));
    expect(app(EnforceStepBudget::class)->startIfWithinBudget($required, Usd::of('1.00'), Usd::of('1.00')))->toBeFalse()
        ->and(asOwner(fn () => $required->fresh()->status))->toBe('blocked')
        ->and($this->agent->starts)->toBe([]);
});

it('still enforces Claude budgets and global pause before optional work', function (bool $paused): void {
    [, $image] = oiReady($this);
    if ($paused) {
        SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]);
    } else {
        asOwner(fn () => $this->client->update(['monthly_ai_budget_usd' => '0.01']));
    }
    app(StartReadySteps::class)->handle();
    expect($this->agent->starts)->toBe([])->and(asOwner(fn () => $image->fresh()->status))->toBe($paused ? 'queued' : 'blocked');
})->with([true, false]);

it('recovers only the exact never-started provider-policy blocker once', function (): void {
    [$run, $image] = oiReady($this);
    app(BlockStep::class)->handle($image, 'policy', 'Provider disabled fixture', ['error' => 'Separately billed provider execution is disabled; explicit owner configuration is required.']);
    expect(app(ResumeOptionalImagery::class)->handle($run->id))->toBe([$image->id])
        ->and(app(ResumeOptionalImagery::class)->handle($run->id))->toBe([])
        ->and(asOwner(fn () => Blocker::query()->where('step_id', $image->id)->sole()->resolution))->toBe('optional_imagery_resumed');
    app(StartReadySteps::class)->handle();
    expect($this->agent->startFor($image->id)->imageBudgetUsd)->toBe(0.0);
});

it('does not recover other blockers, ambiguous attempts or paused work', function (string $reason): void {
    [$run, $image] = oiReady($this);
    app(BlockStep::class)->handle($image, $reason === 'budget' ? 'budget' : 'policy', 'Fixture block', ['error' => $reason === 'different_policy' ? 'Some other policy error' : 'Separately billed provider execution is disabled; explicit owner configuration is required.']);
    if ($reason === 'started') {
        asOwner(fn () => $image->update(['start_count' => 1]));
    } elseif ($reason === 'paused') {
        asOwner(fn () => $this->client->update(['ai_paused_at' => now()]));
    }
    expect(app(ResumeOptionalImagery::class)->handle($run->id))->toBe([])->and(asOwner(fn () => $image->fresh()->status))->toBe('blocked');
})->with(['budget', 'different_policy', 'started', 'paused']);
