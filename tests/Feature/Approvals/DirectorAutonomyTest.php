<?php

declare(strict_types=1);

use App\Modules\Approvals\Application\AdvanceDirectorProduction;
use App\Modules\Approvals\Application\DecideApproval;
use App\Modules\Approvals\Application\DirectorApprovalPolicy;
use App\Modules\Approvals\Application\OpenApproval;
use App\Modules\Approvals\Domain\ApprovalDecision;
use App\Modules\Approvals\Domain\ApprovalRefused;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Approvals\Infrastructure\ApproveInternalDraft;
use App\Modules\Approvals\Infrastructure\DrainProductionContinuations;
use App\Modules\Approvals\Infrastructure\ProcessDirectorAutonomy;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Creative\Infrastructure\QaReview;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Contracts\PreApprovalCheck;
use App\Modules\Shared\Contracts\PreApprovalResult;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\BuildContextPack;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Queue::fake();
    app(LoadWorkflowDefinitions::class)->handle();
    $this->client = makeClient('Director policy client');
    SystemFlag::query()->updateOrCreate(['key' => 'director_autonomy'], ['value' => [
        'enabled' => true, 'policy' => DirectorApprovalPolicy::VERSION, 'effective_from' => now()->subMinute()->toIso8601String(),
    ]]);
});

/** Persisted completion fixture; no provider or fabricated live proof. */
function daGate(object $test, string $workflow = 'concepts', string $kind = 'concept', array $trigger = [], array $review = [], array $questions = [], ?array $content = null, bool $linked = true): array
{
    $run = app(StartWorkflowRun::class)->handle($workflow, $test->client, $trigger, (string) Str::uuid7());

    if ($linked && isset($trigger['production_item'])) {
        // Labelled fixture for an already committed parent continuation. Production writes
        // this row through the approval transaction; a caller trigger alone is insufficient.
        [$parentRun, $parentApproval] = daGate($test);
        app(DecideApproval::class)->approveAsDirector($parentApproval->id);
        asOwner(fn () => DB::table('workflow_continuations')->insert([
            'id' => (string) Str::uuid7(), 'client_id' => $test->client->id, 'approval_id' => $parentApproval->id,
            'run_id' => $parentRun->id, 'definition_key' => $workflow, 'item_key' => $trigger['production_item_key'],
            'trigger' => json_encode($trigger), 'idempotency_key' => $run->idempotency_key,
            'target_run_id' => $run->id, 'status' => 'started', 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    return asOwner(function () use ($run, $workflow, $kind, $review, $questions, $content): array {
        DB::table('workflow_runs')->where('id', $run->id)->update(['status' => 'awaiting_approval']);
        $steps = RunStep::query()->where('run_id', $run->id)->get();
        foreach ($steps as $step) {
            $output = $step->role_key === 'reviewer' ? array_replace(['verdict' => 'pass', 'needs_native_review' => false], $review) : [];
            DB::table('run_steps')->where('id', $step->id)->update(['status' => 'completed', 'output' => json_encode(['output' => (object) $output, 'open_questions' => $questions]), 'finished_at' => now()]);
        }
        $final = RunStep::query()->where('run_id', $run->id)->where('key', 'finalize')->firstOrFail();
        $final->update(['awaiting_approval_kind' => $kind]);
        $id = (string) Str::uuid7();
        Artifact::query()->forceCreate([
            'id' => $id, 'client_id' => $run->client_id, 'run_id' => $run->id, 'step_id' => $final->id, 'role_key' => $final->role_key,
            'kind' => match ($workflow) {
                'monthly_plan' => 'strategy', 'script_package' => 'script_package', 'graphic' => 'graphic', 'carousel' => 'carousel', default => 'concept'
            },
            'title' => 'Labelled policy fixture', 'status' => 'draft', 'content' => $content ?? ['title' => 'Selected concept'],
            'content_hash' => hash('sha256', $id), 'version' => 1, 'lineage_id' => $id,
            'idempotency_key' => hash('sha256', $id), 'request_hash' => hash('sha256', $id), 'submitted_at' => now(),
        ]);
        // This fixture represents a pass on exactly the submitted immutable content.
        $reviewStep = $steps->first(fn (RunStep $s) => $s->role_key === 'reviewer');
        if ($reviewStep !== null) {
            DB::update("update run_steps set output = jsonb_set(output, '{output,artifact_id}', ?::jsonb) where id = ?", [json_encode($id), $reviewStep->id]);
        }
        [$approval] = app(OpenApproval::class)->handle($final, $kind);

        return [$run->refresh(), $approval, $id];
    });
}

it('approves an internal draft once as Director, never as the owner', function (): void {
    [$run, $approval, $artifact] = daGate($this);
    expect(daAdvance())->toBe(['approved' => 1, 'started' => 0]);
    expect(daAdvance())->toBe(['approved' => 0, 'started' => 0]);
    asOwner(function () use ($run, $approval, $artifact): void {
        $row = Approval::query()->findOrFail($approval->id);
        expect($row->status)->toBe('approved')->and($row->decided_by)->toBeNull()
            ->and($row->decision_result['actor'])->toBe('role:director')
            ->and($row->decision_result['policy'])->toBe('internal-creative-v1')
            ->and(Artifact::query()->findOrFail($artifact)->status)->toBe('approved')
            ->and(WorkflowRun::query()->findOrFail($run->id)->outcome)->toBe('approved');
        $event = Event::query()->where('type', 'approval.recorded')->sole();
        expect($event->actor)->toBe('role:director')->and($event->source->value)->toBe('laravel');
    });
});

it('keeps failed, native-language and exceptional reviews with a person', function (array $review, array $questions): void {
    [, $approval] = daGate($this, review: $review, questions: $questions);
    expect(daAdvance()['approved'])->toBe(0)
        ->and(asOwner(fn () => $approval->fresh()->status))->toBe('pending');
})->with([
    [['verdict' => 'block'], []], [['verdict' => 'revise'], []], [['needs_native_review' => true], []],
    [[], ['Which product is approved?']],
]);

it('never treats an unknown or human-sensitive gate as a creative grant', function (string $kind): void {
    [, $approval] = daGate($this, kind: $kind);
    expect(daAdvance()['approved'])->toBe(0)
        ->and(asOwner(fn () => $approval->fresh()->status))->toBe('pending');
})->with(['facts', 'brand_kit', 'publish', 'ad_change', 'contract', 'client_message', 'unknown']);

it('honors global/client pause, disabled policy and pre-activation history', function (string $reason): void {
    [, $approval] = daGate($this);
    match ($reason) {
        'global' => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]),
        'client' => asOwner(fn () => $this->client->update(['ai_paused_at' => now()])),
        'disabled' => SystemFlag::query()->whereKey('director_autonomy')->update(['value' => json_encode(['enabled' => false])]),
        'history' => SystemFlag::query()->whereKey('director_autonomy')->update(['value' => json_encode(['enabled' => true, 'policy' => DirectorApprovalPolicy::VERSION, 'effective_from' => now()->addMinute()->toIso8601String()])]),
    };
    expect(daAdvance()['approved'])->toBe(0)
        ->and(asOwner(fn () => $approval->fresh()->status))->toBe('pending');
})->with(['global', 'client', 'disabled', 'history']);

it('continues each approved item once through exact approved sources and stops at the human production boundary', function (): void {
    $item = ['index' => 0, 'kind' => 'reel', 'date' => '2026-12-02', 'title' => 'A product story'];
    $trigger = ['production_item' => $item, 'production_item_key' => 'plan-item-0'];
    [$concept, , $conceptArtifact] = daGate($this, trigger: $trigger);
    expect(daAdvance())->toBe(['approved' => 1, 'started' => 1]);
    $script = asOwner(fn () => WorkflowRun::query()->where('definition_key', 'script_package')->sole());
    expect($script->trigger['source_artifact_id'])->toBe($conceptArtifact)
        ->and($script->client_id)->toBe($this->client->id);
    expect(daAdvance())->toBe(['approved' => 0, 'started' => 0]);
    asOwner(fn () => DB::table('workflow_continuations')->where('run_id', $concept->id)->update(['status' => 'pending', 'target_run_id' => null, 'last_attempt_at' => null]));
    expect(daAdvance()['started'])->toBe(1)
        ->and(asOwner(fn () => WorkflowRun::query()->where('definition_key', 'script_package')->count()))->toBe(1);
    // A package from a later run continues to a brief, never to filming, publishing or ads.
    [, , $package] = daGate($this, 'script_package', 'script', $trigger);
    expect(daAdvance())->toBe(['approved' => 1, 'started' => 1]);
    $brief = asOwner(fn () => WorkflowRun::query()->where('definition_key', 'production_brief')->sole());
    expect($brief->trigger['approved_script_package_artifact_id'])->toBe($package)
        ->and(asOwner(fn () => DB::table('workflow_continuations')->whereNotIn('definition_key', ['concepts', 'script_package', 'production_brief'])->count()))->toBe(0);
});

it('continues a human approval too and keeps the outbox hidden from another client', function (): void {
    $trigger = ['production_item' => ['index' => 1, 'kind' => 'carousel', 'date' => '2026-12-03', 'title' => 'Carousel'], 'production_item_key' => 'plan-item-1'];
    [$run, $approval] = daGate($this, 'script_package', 'script', $trigger, ['needs_native_review' => true]);
    $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    asOwner(fn () => app(DecideApproval::class)->handle($approval->id, $owner, ApprovalDecision::Approve, null, null, 'human-approval'));
    $other = makeClient('Other client');
    expect(app(DatabaseScope::class)->runAsClient(ClientId::fromString($other->id), fn () => DB::table('workflow_continuations')->count()))->toBe(0);
    expect(daAdvance())->toBe(['approved' => 0, 'started' => 1]);
    expect(asOwner(fn () => WorkflowRun::query()->where('definition_key', 'carousel')->sole()->trigger['source_approval_id']))->toBe($approval->id);
});

it('requires actual passing graphic QA even when the exact spec review passed', function (bool $qaPass, bool $availabilityWarning): void {
    if ($availabilityWarning) {
        config(['orbit.execution_mode' => 'subscription_only', 'orbit.native_subscriptions_enabled' => true]);
    }
    $specId = (string) Str::uuid7();
    [$run, $approval] = daGate($this, 'graphic', 'graphic', content: ['design_spec_artifact_ids' => [$specId]]);
    if ($availabilityWarning) {
        asOwner(fn () => DB::table('run_steps')->where('run_id', $run->id)->where('key', 'imagery')->update([
            'output' => json_encode(['output' => ['image_status' => 'not_configured', 'candidates' => [], 'chosen_asset_id' => null, 'usd_estimate_total' => '0.00'], 'open_questions' => ['Which product is approved?']]),
        ]));
    }
    asOwner(function () use ($run, $specId): void {
        $review = RunStep::query()->where('run_id', $run->id)->where('role_key', 'reviewer')->sole();
        $compose = RunStep::query()->where('run_id', $run->id)->where('key', 'compose')->sole();
        DB::update("update run_steps set output = jsonb_set(output, '{output,design_spec_artifact_id}', ?::jsonb) where id = ?", [json_encode($specId), $compose->id]);
        Artifact::query()->forceCreate([
            'id' => $specId, 'client_id' => $run->client_id, 'run_id' => $run->id, 'step_id' => $review->id, 'role_key' => 'reviewer',
            'kind' => 'design_spec', 'title' => 'Reviewed spec fixture', 'status' => 'draft', 'content' => ['fixture' => true],
            'content_hash' => hash('sha256', $specId), 'version' => 1, 'lineage_id' => $specId,
            'idempotency_key' => hash('sha256', $specId), 'request_hash' => hash('sha256', $specId),
        ]);
        QaReview::query()->create([
            'client_id' => $run->client_id, 'run_id' => $run->id, 'step_id' => $review->id,
            'artifact_version_id' => $specId, 'verdict' => 'pass', 'findings' => [], 'checks_run' => [],
            'needs_native_review' => false, 'pixels_seen' => true, 'idempotency_key' => hash('sha256', $specId),
            'request_hash' => hash('sha256', $specId), 'created_at' => now(),
        ]);
    });
    app()->instance(PreApprovalCheck::class, new class($qaPass) implements PreApprovalCheck
    {
        public function __construct(private readonly bool $passed) {}

        public function evaluate(string $stepId, string $approvalKind): ?PreApprovalResult
        {
            return new PreApprovalResult($this->passed ? 'pass' : 'fail');
        }
    });
    expect(daAdvance()['approved'])->toBe($qaPass && ! $availabilityWarning ? 1 : 0)
        ->and(asOwner(fn () => $approval->fresh()->status))->toBe($qaPass && ! $availabilityWarning ? 'approved' : 'pending');
})->with([[true, false], [false, false], [true, true]]);

it('fans out a fitting monthly plan and refuses over-contract or unsupported plans', function (bool $fits): void {
    $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $base = "/api/v1/clients/{$this->client->id}";
    $contract = $this->actingAs($owner)->postJson("{$base}/contracts", ['title' => 'Internal retainer', 'starts_on' => '2026-01-01', 'period_unit' => 'month', 'status' => 'active', 'value' => ['amount' => '500.00', 'currency' => 'USD']], ['Idempotency-Key' => 'contract'])->assertCreated()->json('data.contract.id');
    $this->postJson("{$base}/contracts/{$contract}/deliverables", ['kind' => 'graphic', 'quantity_per_period' => $fits ? 2 : 1], ['Idempotency-Key' => 'deliverable'])->assertCreated();
    $content = ['items' => [
        ['date' => '2026-12-01', 'format' => 'graphic', 'direction' => 'First item'],
        ['date' => '2026-12-03', 'format' => 'graphic', 'direction' => 'Second item'],
    ]];
    [, $approval] = daGate($this, 'monthly_plan', 'plan', content: $content);
    expect(daAdvance())->toBe(['approved' => $fits ? 1 : 0, 'started' => $fits ? 2 : 0]);
    expect(asOwner(fn () => $approval->fresh()->status))->toBe($fits ? 'approved' : 'pending');
    if ($fits) {
        $runs = asOwner(fn () => WorkflowRun::query()->where('definition_key', 'concepts')->get());
        expect($runs->pluck('trigger.production_item.index')->sort()->values()->all())->toBe([0, 1]);
        $step = asOwner(fn () => RunStep::query()->where('run_id', $runs->first()->id)->where('key', 'brief')->firstOrFail());
        $pack = app(BuildContextPack::class)->handle($step, asOwner(fn () => app(WorkflowDefinitions::class)->stepFor($step)));
        expect($pack->content['untrusted']['approved_source']['artifact_id'])->toBe($runs->first()->trigger['source_artifact_id']);
    }
})->with([true, false]);

it('keeps a committed continuation while paused and recovers after a lost queue callback', function (): void {
    $trigger = ['production_item' => ['index' => 0, 'kind' => 'graphic', 'date' => '2026-12-01', 'title' => 'A graphic'], 'production_item_key' => 'item'];
    [, $approval] = daGate($this, trigger: $trigger);
    app(DecideApproval::class)->approveAsDirector($approval->id);
    asOwner(fn () => $this->client->update(['ai_paused_at' => now()]));
    expect(daAdvance()['started'])->toBe(0)
        ->and(asOwner(fn () => DB::table('workflow_continuations')->where('status', 'pending')->count()))->toBe(1);
    asOwner(fn () => $this->client->update(['ai_paused_at' => null]));
    expect(daAdvance()['started'])->toBe(1);
});

it('records a deferred start and recovers it without losing the approved decision', function (): void {
    $trigger = ['production_item' => ['index' => 0, 'kind' => 'graphic', 'date' => '2026-12-01', 'title' => 'An item'], 'production_item_key' => 'item'];
    [, $approval] = daGate($this, trigger: $trigger);
    app(DecideApproval::class)->approveAsDirector($approval->id);
    DB::table('workflow_definitions')->where('key', 'script_package')->update(['active' => false]);
    expect(daAdvance()['started'])->toBe(0);
    $row = asOwner(fn () => DB::table('workflow_continuations')->where('status', 'pending')->sole());
    expect($row->last_error)->toBe('InvalidArgumentException')->and($row->status)->toBe('pending');
    DB::table('workflow_definitions')->where('key', 'script_package')->update(['active' => true]);
    asOwner(fn () => DB::table('workflow_continuations')->where('id', $row->id)->update(['last_attempt_at' => now()->subMinutes(2)]));
    expect(daAdvance()['started'])->toBe(1)
        ->and(asOwner(fn () => $approval->fresh()->status))->toBe('approved');
});

/** Simulate independent approval jobs, then the separate outbox job, without real queue/provider activity. */
function daAdvance(): array
{
    $approved = 0;
    foreach (asOwner(fn () => Approval::query()->where('status', 'pending')->get()) as $approval) {
        try {
            app(DecideApproval::class)->approveAsDirector($approval->id);
            $approved++;
        } catch (ApprovalRefused) {
        }
    }

    return ['approved' => $approved, 'started' => app(AdvanceDirectorProduction::class)->handle()];
}

it('does not approve a changed final artifact using a pass on an earlier draft', function (): void {
    [$run, $approval, $artifactId] = daGate($this);
    asOwner(function () use ($run, $artifactId): void {
        $final = Artifact::query()->findOrFail($artifactId);
        $oldId = (string) Str::uuid7();
        Artifact::query()->forceCreate([
            'id' => $oldId, 'client_id' => $run->client_id, 'run_id' => $run->id, 'step_id' => $final->step_id, 'role_key' => $final->role_key,
            'kind' => 'concept', 'title' => 'Earlier reviewed content', 'status' => 'draft', 'content' => ['title' => 'Different concept'],
            'content_hash' => hash('sha256', $oldId), 'version' => 2, 'lineage_id' => $final->lineage_id,
            'idempotency_key' => hash('sha256', $oldId), 'request_hash' => hash('sha256', $oldId),
        ]);
        $review = RunStep::query()->where('run_id', $run->id)->where('role_key', 'reviewer')->sole();
        DB::update("update run_steps set output = jsonb_set(output, '{output,artifact_id}', ?::jsonb) where id = ?", [json_encode($oldId), $review->id]);
    });
    expect(daAdvance()['approved'])->toBe(0)->and(asOwner(fn () => $approval->fresh()->status))->toBe('pending');
});

it('does not let paused or repeatedly failed rows starve fresh work for another client', function (): void {
    $trigger = ['production_item' => ['index' => 0, 'kind' => 'graphic', 'date' => '2026-12-01', 'title' => 'An item'], 'production_item_key' => 'item'];
    [, $approval] = daGate($this, trigger: $trigger);
    app(DecideApproval::class)->approveAsDirector($approval->id);
    $row = asOwner(fn () => DB::table('workflow_continuations')->where('status', 'pending')->sole());
    asOwner(function () use ($row): void {
        for ($i = 0; $i < 12; $i++) {
            DB::table('workflow_continuations')->insert(array_replace((array) $row, [
                'id' => (string) Str::uuid7(), 'item_key' => "blocked-{$i}", 'idempotency_key' => "blocked-{$i}", 'created_at' => now()->subHour(),
            ]));
        }
        $this->client->update(['ai_paused_at' => now()]);
    });
    $paused = $this->client;
    $this->client = makeClient('Runnable client');
    [, $next] = daGate($this, trigger: $trigger);
    app(DecideApproval::class)->approveAsDirector($next->id);
    expect(app(AdvanceDirectorProduction::class)->handle())->toBe(1);
    asOwner(function () use ($paused): void {
        $paused->update(['ai_paused_at' => null]);
        DB::table('workflow_continuations')->where('client_id', $paused->id)->update(['last_attempt_at' => now()->subMinutes(2), 'last_error' => 'SomeFailure']);
    });
    [, $fresh] = daGate($this, trigger: $trigger);
    app(DecideApproval::class)->approveAsDirector($fresh->id);
    app(AdvanceDirectorProduction::class)->handle();
    expect(asOwner(fn () => DB::table('workflow_continuations')->where('approval_id', $fresh->id)->value('status')))->toBe('started');
});

it('honors the typed native_review_needed flag from finalization', function (array|bool $flag, bool $shouldApprove): void {
    [$run, $approval] = daGate($this);
    asOwner(fn () => DB::table('run_steps')->where('run_id', $run->id)->where('key', 'finalize')->update([
        'output' => json_encode(['output' => ['native_review_needed' => $flag], 'open_questions' => []]),
    ]));
    expect(daAdvance()['approved'])->toBe($shouldApprove ? 1 : 0)->and(asOwner(fn () => $approval->fresh()->status))->toBe($shouldApprove ? 'approved' : 'pending');
})->with([[true, false], [['ckb'], false], [[], true]]);

it('does not follow caller-invented production item routing without an outbox origin', function (): void {
    $trigger = ['production_item' => ['index' => 0, 'kind' => 'graphic', 'date' => '2026-12-01', 'title' => 'Caller data'], 'production_item_key' => 'item'];
    daGate($this, trigger: $trigger, linked: false);
    expect(daAdvance())->toBe(['approved' => 1, 'started' => 0]);
});

it('keeps carousel order and completeness bound to the reviewed set', function (bool $sameOrder): void {
    $ids = array_map(fn () => (string) Str::uuid7(), range(0, 3));
    $submitted = $sameOrder ? $ids : array_reverse($ids);
    [$run, $approval] = daGate($this, 'carousel', 'graphic', content: ['design_spec_artifact_ids' => $submitted]);
    asOwner(function () use ($run, $ids): void {
        $review = RunStep::query()->where('run_id', $run->id)->where('role_key', 'reviewer')->sole();
        foreach (['cover', 'slide_1', 'slide_2', 'slide_3'] as $index => $key) {
            $specId = $ids[$index];
            $step = RunStep::query()->where('run_id', $run->id)->where('key', $key)->sole();
            DB::update("update run_steps set output = jsonb_set(output, '{output,design_spec_artifact_id}', ?::jsonb) where id = ?", [json_encode($specId), $step->id]);
            Artifact::query()->forceCreate([
                'id' => $specId, 'client_id' => $run->client_id, 'run_id' => $run->id, 'step_id' => $step->id, 'role_key' => $step->role_key,
                'kind' => 'design_spec', 'title' => 'Reviewed carousel spec fixture', 'status' => 'draft', 'content' => ['fixture' => $index],
                'content_hash' => hash('sha256', $specId), 'version' => 1, 'lineage_id' => $specId,
                'idempotency_key' => hash('sha256', $specId), 'request_hash' => hash('sha256', $specId),
            ]);
            QaReview::query()->create([
                'client_id' => $run->client_id, 'run_id' => $run->id, 'step_id' => $review->id,
                'artifact_version_id' => $specId, 'verdict' => 'pass', 'findings' => [], 'checks_run' => [],
                'needs_native_review' => false, 'pixels_seen' => true, 'idempotency_key' => hash('sha256', $specId),
                'request_hash' => hash('sha256', $specId), 'created_at' => now(),
            ]);
        }
    });
    app()->instance(PreApprovalCheck::class, new class implements PreApprovalCheck
    {
        public function evaluate(string $stepId, string $approvalKind): ?PreApprovalResult
        {
            return new PreApprovalResult('pass');
        }
    });
    expect(daAdvance()['approved'])->toBe($sameOrder ? 1 : 0)
        ->and(asOwner(fn () => $approval->fresh()->status))->toBe($sameOrder ? 'approved' : 'pending');
})->with([true, false]);

it('sweeps approval IDs independently and drains committed work without running QA', function (): void {
    $trigger = ['production_item' => ['index' => 0, 'kind' => 'graphic', 'date' => '2026-12-01', 'title' => 'A graphic'], 'production_item_key' => 'item'];
    [, $approved] = daGate($this, trigger: $trigger);
    app(DecideApproval::class)->approveAsDirector($approved->id);
    [, $pending] = daGate($this, 'graphic', 'graphic');
    Queue::fake();
    $qa = new class implements PreApprovalCheck
    {
        public int $calls = 0;

        public function evaluate(string $stepId, string $approvalKind): ?PreApprovalResult
        {
            $this->calls++;
            throw new RuntimeException('Slow QA must not run in sweep/drain.');
        }
    };
    app()->instance(PreApprovalCheck::class, $qa);
    (new ProcessDirectorAutonomy)->handle(app(DatabaseScope::class), app(DirectorApprovalPolicy::class));
    Queue::assertPushed(ApproveInternalDraft::class, fn ($job) => $job->approvalId === $pending->id);
    Queue::assertPushed(DrainProductionContinuations::class);
    (new DrainProductionContinuations)->handle(app(AdvanceDirectorProduction::class));
    expect($qa->calls)->toBe(0)->and(asOwner(fn () => DB::table('workflow_continuations')->where('approval_id', $approved->id)->value('status')))->toBe('started');
});
