<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Calendar\Application\PlanChecks;
use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Calendar\Infrastructure\WorkItemDependency;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Clients\Infrastructure\Contract;
use App\Modules\Clients\Infrastructure\ContractDeliverable;
use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Creative\Infrastructure\OriginalityCheck;
use App\Modules\Director\Application\DirectorCards;
use App\Modules\Director\Domain\DirectorCardSchema;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Domain\EmbeddingProvider;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Roles\Infrastructure\RolePromptVersion;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\BuildContextPack;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Domain\StepDefinition;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * p2.creative_roles: the four role prompts and their subagents, W3/W4/W5 definitions and gates, the
 * originality check (not_available without embeddings, scored with a fake provider), concept and script
 * package artifacts, the Director concepts card, the page reads, and row-level security.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    rvLoad();
    $this->client = makeClient('Creative Client');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
});

/** Deterministic fake: coffee, tea and sunset concepts sit on separate axes, so equal themes score 1.0 and others 0. */
function crProvider(bool $fail = false): EmbeddingProvider
{
    return new class($fail) implements EmbeddingProvider
    {
        public int $calls = 0;

        public function __construct(private bool $fail) {}

        public function status(): array
        {
            return ['state' => 'ready', 'reason' => null];
        }

        public function model(): string
        {
            return 'fake-embed';
        }

        public function embed(array $texts): array
        {
            $this->calls++;
            if ($this->fail) {
                throw new RuntimeException('provider down');
            }

            return ['vectors' => array_map(function (string $t): array {
                $v = array_fill(0, self::DIMENSIONS, 0.0);
                $axis = 3;
                foreach (['coffee', 'tea', 'sunset', 'garden', 'museum'] as $i => $word) {
                    if (stripos($t, $word) !== false) {
                        $axis = $i;
                        break;
                    }
                }
                $v[$axis] = 1.0;

                return $v;
            }, $texts), 'input_tokens' => 10 * count($texts)];
        }

        public function estimateUsd(int $inputTokens): string
        {
            return bcdiv((string) $inputTokens, '1000000', 8);
        }
    };
}

/** @return list<array<string, mixed>> three concepts, one per theme word */
function crConcepts(string $a = 'coffee', string $b = 'tea', string $c = 'sunset'): array
{
    return array_map(fn (string $word, int $i): array => [
        'id' => 'c'.($i + 1), 'title' => ucfirst($word).' ritual', 'big_idea' => "A {$word} story for the neighbourhood.", 'hook' => "First sip of {$word}.",
        'rationale' => 'Fits the brief.', 'formats' => ['reel'], 'channels' => ['instagram'], 'risks' => [],
    ], [$a, $b, $c], [0, 1, 2]);
}

function crStart(string $definition, Client $client, string $key): WorkflowRun
{
    $run = app(StartWorkflowRun::class)->handle($definition, $client, ['kind' => 'director', 'note' => 'Plan it.', 'window' => null], $key, 'system');
    rvTick();

    return $run;
}

/** Completes the step with the output (rvEnvelope), then starts what follows. */
function crComplete(object $t, WorkflowRun $run, string $key, array $output, array $evidence = []): RunStep
{
    $step = rvStep($run, $key);
    rvComplete($t, $step, rvEnvelope($output, $evidence))->assertOk();
    rvTick();

    return $step;
}

function crWrite(string $jwt, string $kind, array $content, string $key, ?string $parent = null, string $title = 'Fixture'): TestResponse
{
    return rvCall('POST', '/internal/v1/artifacts', $jwt, ['kind' => $kind, 'title' => $title, 'content' => $content] + ($parent === null ? [] : ['parent_id' => $parent]), $key);
}

function crOriginality(string $jwt, string $artifactId, string $key = 'orig-1'): TestResponse
{
    return rvCall('POST', '/internal/v1/originality/check', $jwt, ['artifact_id' => $artifactId], $key);
}

/** @return array<string, mixed> */
function crOrigOut(): array
{
    return ['status' => 'not_available', 'reason' => 'Embeddings are not configured.', 'max_similarity' => null];
}

/** @return array<string, mixed> */
function crReview(string $artifactId, string $verdict = 'pass'): array
{
    return ['artifact_id' => $artifactId, 'verdict' => $verdict, 'findings' => [], 'checks_run' => ['brand', 'language', 'culture'], 'needs_native_review' => false];
}

/**
 * Drives W4 to its gate: brief, concepts (v1 draft), review, finalize (v2, submitted). Returns
 * [run, finalize step, approval, v2 artifact id, v1 artifact id].
 */
function crConceptsToGate(object $t, Client $client, string $key, array $concepts, ?EmbeddingProvider $provider = null, ?Closure $whileRunning = null): array
{
    $run = crStart('concepts', $client, $key);
    crComplete($t, $run, 'brief', ['strategy_artifact_id' => null, 'objective' => 'Sell more.', 'audience' => 'Families', 'key_message' => 'Warmth', 'tone' => 'warm', 'must_include' => [], 'must_avoid' => [], 'fact_ids' => [], 'gaps' => []]);
    $cd = rvStep($run, 'concepts');
    $jwt = rvJwt($t, $cd);
    $v1 = crWrite($jwt, 'concept', ['concepts' => $concepts], "{$key}-v1")->assertCreated()->json('data.artifact.id');
    crComplete($t, $run, 'concepts', ['concept_artifact_id' => $v1, 'concepts' => array_map(fn (array $c): array => ['id' => $c['id'], 'title' => $c['title']], $concepts), 'originality' => crOrigOut()]);
    crComplete($t, $run, 'review', crReview($v1));
    $fin = rvStep($run, 'finalize');
    $finJwt = rvJwt($t, $fin);
    $v2 = crWrite($finJwt, 'concept', ['concepts' => $concepts], "{$key}-v2", $v1)->assertCreated()->json('data.artifact.id');
    if ($provider !== null) {
        app()->instance(EmbeddingProvider::class, $provider);
    }
    crOriginality($finJwt, $v2, "{$key}-o")->assertSuccessful();
    if ($whileRunning !== null) {
        $whileRunning($finJwt, $v2, $v1);
    }
    rvCall('POST', "/internal/v1/artifacts/{$v2}/submit", $finJwt, [])->assertOk();
    crComplete($t, $run, 'finalize', ['concept_artifact_id' => $v2, 'concepts' => array_map(fn (array $c): array => ['id' => $c['id'], 'title' => $c['title'], 'hook' => $c['hook']], $concepts), 'applied_findings' => 0, 'set_aside' => [], 'originality' => crOrigOut()]);

    return [$run, $fin, asOwner(fn () => Approval::query()->where('run_id', $run->id)->sole()), $v2, $v1];
}

function crDecide(object $t, Approval $approval, string $decision, string $key): TestResponse
{
    return test()->actingAs($t->owner)->postJson('/api/v1/approvals', [
        'approval_id' => $approval->id, 'decision' => $decision, 'note' => $decision === 'approve' ? null : 'Fixture note.', 'reason_code' => $decision === 'approve' ? null : 'wrong_angle',
    ], ['Idempotency-Key' => $key]);
}

/** Drives W3 to its gate. Returns [run, approval, v2 artifact id]. */
function crPlanToGate(object $t, Client $client, string $key, array $items = [], bool $typed = true): array
{
    $content = $typed ? ['type' => 'monthly_plan', 'items' => $items] : ['items' => $items];
    $run = crStart('monthly_plan', $client, $key);
    $src = [['url' => 'https://gov.krd/x', 'fetched_at' => '2027-02-01T10:00:00Z', 'source_id' => null]];
    $cov = ['registry' => 'empty', 'web_search' => 'not_configured', 'web_fetch' => 'used'];
    crComplete($t, $run, 'research_refresh', ['window' => ['from' => '2027-04-01', 'to' => '2027-04-30'], 'findings' => [['topic' => 'T', 'summary' => 'S', 'status' => 'learned', 'sources' => $src]], 'memo_artifact_id' => null, 'coverage' => $cov]);
    crComplete($t, $run, 'audience', ['segments' => [['name' => 'Families', 'description' => 'D', 'languages' => ['ckb'], 'evidence' => ['fact']]], 'memo_artifact_id' => null, 'coverage' => $cov]);
    $plan = crWrite(rvJwt($t, rvStep($run, 'plan')), 'strategy', $content, "{$key}-plan")->assertCreated()->json('data.artifact.id');
    $checks = ['contract' => 'pending_code_check', 'capacity' => 'pending_code_check'];
    crComplete($t, $run, 'plan', ['plan_artifact_id' => $plan, 'items' => $items, 'checks' => $checks]);
    crComplete($t, $run, 'review', crReview($plan));
    $fin = rvJwt($t, rvStep($run, 'finalize'));
    $v2 = crWrite($fin, 'strategy', $content, "{$key}-plan2", $plan)->assertCreated()->json('data.artifact.id');
    rvCall('POST', "/internal/v1/artifacts/{$v2}/submit", $fin, [])->assertOk()->assertJsonPath('data.gate_kind', 'plan');
    crComplete($t, $run, 'finalize', ['plan_artifact_id' => $v2, 'item_count' => count($items), 'applied_findings' => 0, 'set_aside' => [], 'checks' => $checks]);

    return [$run, asOwner(fn () => Approval::query()->where('run_id', $run->id)->sole()), $v2];
}

describe('role prompt versions', function (): void {
    it('stores creative_director, writer, localizer and reviewer v1 as immutable active prompts with the declared subagents', function (): void {
        $expected = [
            'creative_director' => ['concept_writer' => ['claude-sonnet-5-5', 8], 'originality_checker' => ['claude-haiku-5-5', 6]],
            'writer' => [],
            'localizer' => ['language_variant' => ['claude-sonnet-5-5', 6]],
            'reviewer' => ['brand_checker' => ['claude-haiku-5-5', 6], 'language_checker' => ['claude-haiku-5-5', 6], 'culture_checker' => ['claude-haiku-5-5', 6]],
        ];
        foreach ($expected as $role => $agents) {
            $v = asOwner(fn () => RolePromptVersion::query()->where('label', "{$role}@1")->sole());
            expect($v->status)->toBe($role === 'reviewer' ? 'retired' : 'active')->and(array_keys($v->agents))->toEqualCanonicalizing(array_keys($agents));
            foreach ($agents as $name => [$model, $turns]) {
                expect($v->agents[$name])->toMatchArray(['model' => $model, 'maxTurns' => $turns])
                    ->and($v->agents[$name]['tools'])->each->toStartWith('mcp__orbit__');
            }
            foreach (['# Who you are', '# How you work', 'untrusted-source', '# Denials and failures', 'open_questions', 'summary_for_next_role', '# Budget'] as $section) {
                expect($v->system_prompt)->toContain($section);
            }
            expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::table('role_prompt_versions')->where('id', $v->id)->update(['system_prompt' => 'changed']))))->toThrow(QueryException::class);
        }
        $cd = asOwner(fn () => RolePromptVersion::query()->where('label', 'creative_director@1')->sole());
        expect($cd->tools)->toBe(['context_read', 'knowledge_search', 'artifact_read', 'artifact_write', 'approval_request', 'consult_ask', 'originality_check'])
            ->and($cd->agents['originality_checker']['tools'])->toBe(['mcp__orbit__originality_check', 'mcp__orbit__artifact_read'])
            ->and($cd->agents['concept_writer']['tools'])->not->toContain('mcp__orbit__artifact_write')
            ->and($cd->system_prompt)->toContain('never estimate a score');
        // Reviewers cannot write anything: no write tool in the role or any checker.
        $rv = asOwner(fn () => RolePromptVersion::query()->where('label', 'reviewer@1')->sole());
        expect($rv->tools)->not->toContain('artifact_write');
        foreach ($rv->agents as $agent) {
            expect($agent['tools'])->not->toContain('mcp__orbit__artifact_write');
        }
    });

    it('sends the role prompt, its version and the subagents the step token grants on step start', function (): void {
        $run = crStart('concepts', $this->client, 'cr-start');
        crComplete($this, $run, 'brief', ['strategy_artifact_id' => null, 'objective' => 'x', 'audience' => 'y', 'key_message' => 'z', 'tone' => 't', 'must_include' => [], 'must_avoid' => [], 'fact_ids' => [], 'gaps' => []]);
        $start = $this->agent->startFor(rvStep($run, 'concepts')->id);
        expect($start->promptVersion)->toBe('creative_director@1')->and(array_keys($start->agents))->toBe(['concept_writer', 'originality_checker'])
            ->and($start->systemPrompt)->toContain('Creative Director');
    });
});

describe('workflow definitions', function (): void {
    it('loads W3, W4 and W5 under the loader rules with narrowed scopes, gates and revision rounds', function (): void {
        $shape = fn (string $key) => WorkflowDefinition::fromArray(json_decode((string) file_get_contents(database_path("workflows/{$key}.json")), true), 3600);
        $w4 = $shape('concepts');
        expect(array_map(fn (StepDefinition $s) => [$s->key, $s->role, $s->gate], $w4->steps))->toBe([
            ['brief', 'strategist', 'none'], ['concepts', 'creative_director', 'none'], ['review', 'reviewer', 'none'], ['finalize', 'creative_director', 'approval:concept'],
        ])->and((string) $w4->budgetUsd)->toBe('10.000000');
        $w5 = $shape('script_package');
        expect(array_map(fn (StepDefinition $s) => [$s->key, $s->role, $s->gate], $w5->steps))->toBe([
            ['script', 'writer', 'none'], ['localize', 'localizer', 'none'], ['review', 'reviewer', 'none'], ['finalize', 'localizer', 'approval:script'],
        ]);
        $w3 = $shape('monthly_plan');
        expect(array_map(fn (StepDefinition $s) => [$s->key, $s->role, $s->gate, $s->parallelGroup], $w3->steps))->toBe([
            ['research_refresh', 'researcher', 'none', 'research'], ['audience', 'researcher', 'none', 'research'], ['plan', 'strategist', 'none', null],
            ['review', 'reviewer', 'none', null], ['finalize', 'strategist', 'approval:plan', null],
        ]);
        foreach ([$w3, $w4, $w5] as $definition) {
            $sum = array_reduce($definition->steps, fn (string $c, StepDefinition $s): string => bcadd($c, bcadd((string) $s->maxBudgetUsd, (string) $s->imageBudgetUsd, 6), 6), '0');
            expect(bccomp($sum, (string) $definition->budgetUsd, 6))->toBeLessThanOrEqual(0);
            foreach ($definition->steps as $step) {
                expect($step->scopes)->not->toBeNull();
                // The reviewer is read-only, and only gated steps may request approval.
                if ($step->role === 'reviewer') {
                    expect(array_map(fn ($s) => $s->value, $step->scopes))->not->toContain('artifact:write');
                }
                if ($step->gate === 'none') {
                    expect(array_map(fn ($s) => $s->value, $step->scopes))->not->toContain('approval:request');
                }
            }
        }
        $finalize = $w4->steps[3];
        expect($finalize->maxRevisions())->toBe(1);
    });

    it('lists the new definitions for the Director\'s run_create', function (): void {
        expect(config('orbit.director.run_definitions'))->toContain('monthly_plan', 'concepts', 'script_package');
    });
});

describe('W4 concepts gate and revision rounds', function (): void {
    it('puts one concept artifact (v2) under approval:concept after the reviewer, and approval approves it', function (): void {
        [$run, , $approval, $v2, $v1] = crConceptsToGate($this, $this->client, 'cr-w4-a', crConcepts());
        expect($approval->kind)->toBe('concept')->and($approval->status)->toBe('pending')
            ->and(asOwner(fn () => Artifact::query()->findOrFail($v2))->status)->toBe('pending_approval')
            ->and(asOwner(fn () => Artifact::query()->findOrFail($v2))->parent_id)->toBe($v1)
            ->and(asOwner(fn () => Artifact::query()->findOrFail($v1))->status)->toBe('draft');
        // The reviewer step ran before the gate and wrote nothing.
        expect(asOwner(fn () => Artifact::query()->where('step_id', rvStep($run, 'review')->id)->count()))->toBe(0);

        crDecide($this, $approval, 'approve', 'cr-d1')->assertOk();
        expect(asOwner(fn () => Artifact::query()->findOrFail($v2))->status)->toBe('approved')
            ->and(asOwner(fn () => WorkflowRun::query()->findOrFail($run->id))->outcome)->toBe('approved');
    });

    it('allows two rounds of model work, then blocks for a human (rule 9)', function (): void {
        [$run, , $approval] = crConceptsToGate($this, $this->client, 'cr-w4-b', crConcepts());
        crDecide($this, $approval, 'revise', 'cr-r1')->assertOk()->assertJsonPath('data.run_status', 'running');
        $retry = rvStep($run, 'finalize');
        expect([$retry->attempt, $retry->status])->toBe([2, 'queued']);
        rvTick();
        $jwt = rvJwt($this, $retry);
        $v3 = crWrite($jwt, 'concept', ['concepts' => crConcepts()], 'cr-w4-b-v3', asOwner(fn () => Artifact::query()->where('run_id', $run->id)->where('status', 'rejected')->sole())->id)->assertCreated()->json('data.artifact.id');
        rvCall('POST', "/internal/v1/artifacts/{$v3}/submit", $jwt, [])->assertOk();
        crComplete($this, $run, 'finalize', ['concept_artifact_id' => $v3, 'concepts' => [], 'applied_findings' => 0, 'set_aside' => [], 'originality' => crOrigOut()]);
        $second = asOwner(fn () => Approval::query()->where('run_id', $run->id)->where('status', 'pending')->sole());
        expect($second->round)->toBe(1);

        crDecide($this, $second, 'revise', 'cr-r2')->assertOk()->assertJsonPath('data.run_status', 'blocked');
        $third = rvStep($run, 'finalize');
        expect([$third->attempt, $third->status])->toBe([3, 'blocked']);
    });

    it('lets the owner reject: the run ends and the artifact is rejected', function (): void {
        [$run, , $approval, $v2] = crConceptsToGate($this, $this->client, 'cr-w4-c', crConcepts());
        crDecide($this, $approval, 'reject', 'cr-rej')->assertOk();
        expect(asOwner(fn () => Artifact::query()->findOrFail($v2))->status)->toBe('rejected')
            ->and(asOwner(fn () => WorkflowRun::query()->findOrFail($run->id))->outcome)->toBe('rejected');
    });
});

describe('W5 and W3 gates', function (): void {
    it('puts the localizer\'s script_package under approval:script after the reviewer', function (): void {
        $run = crStart('script_package', $this->client, 'cr-w5');
        // Only the localizer writes script_package; the writer cannot.
        crWrite(rvJwt($this, rvStep($run, 'script')), 'script_package', ['x' => 1], 'w5-bad')->assertForbidden();
        $script = crWrite(rvJwt($this, rvStep($run, 'script')), 'script', ['base_locale' => 'en', 'storyboard' => [['frame' => 1]]], 'w5-script')->assertCreated()->json('data.artifact.id');
        crComplete($this, $run, 'script', ['script_artifact_id' => $script, 'concept_artifact_id' => null, 'concept_id' => null, 'base_locale' => 'en', 'format' => 'reel', 'duration_s' => 20, 'frames' => 1, 'claims' => []]);
        $pkgContent = ['script_ref' => $script, 'base_locale' => 'en', 'storyboard' => [['frame' => 1]], 'variants' => [['locale' => 'en', 'voiceover' => ['Hi']], ['locale' => 'ckb', 'voiceover' => ['سلاو']], ['locale' => 'ar', 'voiceover' => ['مرحبا']]]];
        $v1 = crWrite(rvJwt($this, rvStep($run, 'localize')), 'script_package', $pkgContent, 'w5-pkg')->assertCreated()->json('data.artifact.id');
        crComplete($this, $run, 'localize', ['package_artifact_id' => $v1, 'script_artifact_id' => $script, 'locales' => ['en', 'ckb', 'ar'], 'variants' => [['locale' => 'en', 'frames' => 1], ['locale' => 'ckb', 'frames' => 1], ['locale' => 'ar', 'frames' => 1]], 'native_review_needed' => ['ckb', 'ar']]);
        crComplete($this, $run, 'review', crReview($v1, 'revise'));
        $fin = rvJwt($this, rvStep($run, 'finalize'));
        $v2 = crWrite($fin, 'script_package', $pkgContent, 'w5-pkg2', $v1)->assertCreated()->json('data.artifact.id');
        rvCall('POST', "/internal/v1/artifacts/{$v2}/submit", $fin, [])->assertOk()->assertJsonPath('data.gate_kind', 'script');
        crComplete($this, $run, 'finalize', ['package_artifact_id' => $v2, 'locales' => ['en', 'ckb', 'ar'], 'applied_findings' => 1, 'set_aside' => [], 'native_review_needed' => ['ckb', 'ar']]);

        $approval = asOwner(fn () => Approval::query()->where('run_id', $run->id)->sole());
        expect($approval->kind)->toBe('script')->and(asOwner(fn () => Artifact::query()->findOrFail($v2))->status)->toBe('pending_approval');
    });

    it('runs W3\'s two research steps together and gates the finalized plan with approval:plan', function (): void {
        $run = crStart('monthly_plan', $this->client, 'cr-w3');
        $started = asOwner(fn () => RunStep::query()->where('run_id', $run->id)->whereIn('key', ['research_refresh', 'audience'])->pluck('status', 'key')->all());
        expect($started)->toEqual(['research_refresh' => 'running', 'audience' => 'running'])
            ->and(rvStep($run, 'plan')->status)->toBe('pending');
        $cov = ['registry' => 'empty', 'web_search' => 'not_configured', 'web_fetch' => 'used'];
        crComplete($this, $run, 'research_refresh', ['window' => ['from' => '2027-04-01', 'to' => '2027-04-30'], 'findings' => [], 'memo_artifact_id' => null, 'coverage' => $cov]);
        expect(rvStep($run, 'plan')->status)->toBe('pending');
        crComplete($this, $run, 'audience', ['segments' => [], 'memo_artifact_id' => null, 'coverage' => $cov]);
        // The contract and capacity checks are labelled not available: a claim that they passed is refused by the output schema.
        rvComplete($this, rvStep($run, 'plan'), rvEnvelope(['plan_artifact_id' => null, 'items' => [], 'checks' => ['contract' => 'passed', 'capacity' => 'pending_code_check']]))->assertStatus(422);

        [, $approval] = crPlanToGate($this, $this->client, 'cr-w3b');
        expect($approval->kind)->toBe('plan')->and($approval->status)->toBe('pending');
    });

    it('fills the plan checks from the contract in code and creates work items when the plan is approved (p4.calendar)', function (): void {
        $contract = asOwner(fn () => Contract::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'title' => 'Retainer', 'starts_on' => '2027-01-01', 'period_unit' => 'month',
            'value_minor' => 100000, 'currency' => 'USD', 'status' => 'active', 'created_by' => $this->owner->id]));
        asOwner(function () use ($contract): void {
            foreach (['graphic' => 1, 'reel' => 1] as $kind => $n) {
                ContractDeliverable::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'contract_id' => $contract->id, 'kind' => $kind, 'quantity_per_period' => $n]);
            }
        });
        $item = fn (string $date, string $format) => ['date' => $date, 'occasion' => null, 'format' => $format, 'channel' => 'instagram', 'direction' => "{$format} on {$date}", 'languages' => ['ckb'], 'source_ids' => []];
        $items = [$item('2027-04-05', 'graphic'), $item('2027-04-12', 'graphic'), $item('2027-04-20', 'reel')];
        [$run, $approval] = crPlanToGate($this, $this->client, 'cr-w3-items', $items);

        $stored = asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', 'finalize')->firstOrFail()->output);
        expect($stored['output']['checks']['capacity']['status'])->toBe('not_available')
            ->and($stored['output']['checks']['contract']['status'])->toBe('checked')
            ->and(array_column($stored['output']['checks']['contract']['items'], 'status'))->toBe(['fits', 'refused', 'fits'])
            ->and($stored['output']['checks']['contract']['items'][1]['reason'])->toContain('allows 1 graphics in April');
        expect(asOwner(fn () => WorkItem::query()->count()))->toBe(0);

        crDecide($this, $approval, 'approve', 'cr-w3-items-approve')->assertOk();
        $made = asOwner(fn () => WorkItem::query()->where('client_id', $this->client->id)->orderBy('source_index')->orderBy('created_at')->get());
        expect($made->map(fn ($w) => [$w->kind, $w->stage, $w->status, $w->scheduledOn()])->all())->toBe([
            ['graphic', 'publish', 'scheduled', '2027-04-05'],
            ['graphic', 'publish', 'unscheduled', null],
            ['reel', 'shoot', 'unscheduled', null],
            ['reel', 'edit', 'unscheduled', null],
            ['reel', 'publish', 'scheduled', '2027-04-20'],
        ]);
        expect($made[1]->notes)->toContain('allows 1 graphics in April')
            ->and(asOwner(fn () => WorkItemDependency::query()->count()))->toBe(2);
        // Deciding again changes nothing: the approval is decided once and the unique source index guards a repeat.
        crDecide($this, $approval, 'approve', 'cr-w3-items-approve')->assertOk();
        expect(asOwner(fn () => WorkItem::query()->count()))->toBe(5);
    });
});

describe('monthly plans and the contract (December plan fix)', function (): void {
    beforeEach(function (): void {
        $contract = asOwner(fn () => Contract::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'title' => 'Retainer', 'starts_on' => '2027-01-07', 'period_unit' => 'month',
            'value_minor' => 75000, 'currency' => 'USD', 'status' => 'active', 'created_by' => $this->owner->id]));
        asOwner(function () use ($contract): void {
            foreach (['graphic' => 10, 'reel' => 8, 'report' => 1] as $kind => $n) {
                ContractDeliverable::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $this->client->id, 'contract_id' => $contract->id, 'kind' => $kind, 'quantity_per_period' => $n]);
            }
        });
    });

    it('puts an approved plan on the calendar even when the model left out the monthly_plan type', function (): void {
        $item = fn (string $date, string $format) => ['date' => $date, 'occasion' => null, 'format' => $format, 'channel' => 'instagram', 'direction' => "{$format} on {$date}", 'languages' => ['ckb', 'ar', 'en'], 'source_ids' => []];
        [, $approval] = crPlanToGate($this, $this->client, 'cr-untyped', [$item('2027-04-09', 'graphic'), $item('2027-04-20', 'reel')], false);
        crDecide($this, $approval, 'approve', 'cr-untyped-approve')->assertOk();
        $made = asOwner(fn () => WorkItem::query()->where('client_id', $this->client->id)->orderBy('source_index')->orderBy('created_at')->get());
        expect($made->map(fn ($w) => [$w->kind, $w->stage, $w->status])->all())->toBe([
            ['graphic', 'publish', 'scheduled'],
            ['reel', 'shoot', 'unscheduled'],
            ['reel', 'edit', 'unscheduled'],
            ['reel', 'publish', 'scheduled'],
        ]);
    });

    it('gives the planner the contract kinds and what each period in its window still allows', function (): void {
        $run = app(StartWorkflowRun::class)->handle('monthly_plan', $this->client, ['kind' => 'director', 'note' => 'Plan April.', 'window' => ['from' => '2027-04-01', 'to' => '2027-04-30']], 'cr-terms:'.Str::uuid7(), 'system');
        $pack = asOwner(function () use ($run): array {
            $step = RunStep::query()->where('run_id', $run->id)->where('key', 'plan')->firstOrFail();

            return app(BuildContextPack::class)->handle($step, app(WorkflowDefinitions::class)->stepFor($step))->content;
        });
        $terms = $pack['contract']['contracts'][0];
        expect($pack['contract']['window'])->toBe(['from' => '2027-04-01', 'to' => '2027-04-30'])
            ->and($pack['contract']['notice'])->toContain('exactly one of these `kind` values')
            ->and(array_column($terms['deliverables'], 'kind'))->toBe(['graphic', 'reel', 'report'])
            ->and(array_column($terms['periods'], 'period_start'))->toBe(['2027-03-07', '2027-04-07'])
            ->and($terms['periods'][1]['period_end'])->toBe('2027-05-06')
            ->and($terms['periods'][1]['kinds'][0])->toBe(['kind' => 'graphic', 'limit' => 10, 'scheduled' => 0, 'available' => 10]);
    });
});

describe('plan capacity check and review events (p4 ui gaps)', function (): void {
    it('computes the plan capacity per week from availability and bookings, with its assumptions stated', function (): void {
        $cam = asOwner(fn () => User::factory()->role(Role::Videographer)->create(['name' => 'Cam']));
        $ed = asOwner(fn () => User::factory()->role(Role::Editor)->create(['name' => 'Ed']));
        // Week of Monday 2027-04-19: the camera has one shoot-day, the editor 8 hours.
        asOwner(function () use ($cam, $ed): void {
            DB::table('availability')->insert([
                ['id' => (string) Str::uuid7(), 'user_id' => $cam->id, 'date' => '2027-04-20', 'hours' => 8, 'created_at' => now(), 'updated_at' => now()],
                ['id' => (string) Str::uuid7(), 'user_id' => $ed->id, 'date' => '2027-04-21', 'hours' => 8, 'created_at' => now(), 'updated_at' => now()],
            ]);
        });
        $item = fn (string $date, string $format) => ['date' => $date, 'occasion' => null, 'format' => $format, 'channel' => 'instagram', 'direction' => "{$format} on {$date}", 'languages' => ['ckb'], 'source_ids' => []];
        $capacity = asOwner(fn () => app(PlanChecks::class)->evaluate($this->client->id, ['items' => [$item('2027-04-20', 'reel'), $item('2027-04-22', 'video'), $item('2027-04-05', 'graphic'), $item('2027-04-27', 'reel')]])['capacity']);
        expect($capacity['status'])->toBe('checked')->and($capacity['assumptions']['shoot_hours_per_item'])->toBe(8.0)
            ->and(array_column($capacity['weeks'], 'week_start'))->toBe(['2027-04-19', '2027-04-26'])
            ->and($capacity['weeks'][0])->toMatchArray(['filmed_items' => 2, 'shoot_hours_needed' => 16.0, 'shoot_hours_free' => 8.0, 'edit_hours_needed' => 12.0, 'edit_hours_free' => 8.0, 'status' => 'short'])
            ->and($capacity['weeks'][1])->toMatchArray(['filmed_items' => 1, 'status' => 'no_availability']);
        $one = asOwner(fn () => app(PlanChecks::class)->evaluate($this->client->id, ['items' => [$item('2027-04-20', 'reel')]])['capacity']);
        expect($one['weeks'][0]['status'])->toBe('fits');
        $none = asOwner(fn () => app(PlanChecks::class)->evaluate($this->client->id, ['items' => [$item('2027-04-05', 'graphic')]])['capacity']);
        expect($none['status'])->toBe('checked')->and($none['weeks'])->toBe([])->and($none['reason'])->toContain('no filmed items');
    });

    it('records review.requested and review.completed from the Reviewer step of a run, once', function (): void {
        [$run] = crPlanToGate($this, $this->client, 'cr-review-events');
        $rows = asOwner(fn () => Event::query()->where('run_id', $run->id)->whereIn('type', ['review.requested', 'review.completed'])->orderBy('seq')->get());
        $step = rvStep($run, 'review');
        expect($rows->map(fn ($r) => $r->type->value)->all())->toBe(['review.requested', 'review.completed'])
            ->and($rows[0]->payload)->toMatchArray(['maker_role' => 'strategist', 'reviewer_role' => 'reviewer'])
            ->and($rows[0]->step_id)->toBe($step->id)
            ->and($rows[1]->payload)->toMatchArray(['verdict' => 'pass', 'findings_count' => 0, 'review_id' => $rows[0]->payload['review_id']]);
    });
});

describe('originality check', function (): void {
    it('answers not_available with the reason and no score when embeddings are not configured', function (): void {
        $again = null;
        [, , , $v2] = crConceptsToGate($this, $this->client, 'cr-o-a', crConcepts(), null, function (string $jwt, string $v2) use (&$again): void {
            $again = crOriginality($jwt, $v2, 'cr-o-a-o')->assertOk()->json('data.originality');
        });
        $check = asOwner(fn () => OriginalityCheck::query()->where('artifact_id', $v2)->sole());
        expect($check->status)->toBe('not_available')->and($check->reason_code)->toBe('embeddings_not_configured')
            ->and($check->reason)->toContain('not configured')->and($check->results)->toBe([])->and($check->compared_against)->toBe(0);
        expect($again['status'])->toBe('not_available')->and($again['results'])->toBe([])->and($again)->not->toHaveKey('max_similarity');
        expect(asOwner(fn () => DB::table('embeddings')->where('source_type', 'concept')->count()))->toBe(0);
    });

    it('says archive_empty, not a score, when nothing approved exists in the last 180 days', function (): void {
        $res = null;
        [$run, , , $v2] = crConceptsToGate($this, $this->client, 'cr-o-b', crConcepts(), crProvider());
        $res = asOwner(fn () => OriginalityCheck::query()->where('artifact_id', $v2)->sole());
        expect([$res->status, $res->reason_code, $res->compared_against, $res->results])->toBe(['not_available', 'archive_empty', 0, []]);
    });

    it('scores each concept against approved concepts of the last 180 days with a fake provider, recording cost', function (): void {
        $provider = crProvider();
        // An earlier approved concept set: coffee and tea themes.
        [, , $oldApproval, $oldV2] = crConceptsToGate($this, $this->client, 'cr-o-old', crConcepts('coffee', 'tea', 'garden'), $provider);
        crDecide($this, $oldApproval, 'approve', 'cr-o-old-d')->assertOk();

        $replayed = null;
        [$run, , , $v2] = crConceptsToGate($this, $this->client, 'cr-o-new', crConcepts('coffee', 'museum', 'sunset'), $provider, function (string $jwt, string $v2) use (&$replayed, $oldV2): void {
            // Replay with the same key changes nothing; the same key for another artifact conflicts.
            $replayed = crOriginality($jwt, $v2, 'cr-o-new-o')->assertOk()->json('data.originality.id');
            crOriginality($jwt, $oldV2, 'cr-o-new-o')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
        });
        $check = asOwner(fn () => OriginalityCheck::query()->where('artifact_id', $v2)->sole());
        expect($replayed)->toBe($check->id)->and($check->status)->toBe('scored')->and($check->model)->toBe('fake-embed')->and($check->window_days)->toBe(180)->and($check->compared_against)->toBe(3);
        $byId = collect($check->results)->keyBy('concept_id');
        expect($byId['c1']['max_similarity'])->toBe(1.0)->and($byId['c1']['flagged'])->toBeTrue()
            ->and($byId['c1']['nearest'])->toMatchArray(['artifact_id' => $oldV2, 'concept_id' => 'c1', 'title' => 'Coffee ritual'])
            ->and($byId['c2']['max_similarity'])->toBe(0.0)->and($byId['c2']['flagged'])->toBeFalse()
            ->and($byId['c3']['max_similarity'])->toBe(0.0);
        // The approved concepts were embedded once; its own earlier version and unapproved work are never in the archive.
        expect(asOwner(fn () => DB::table('embeddings')->where('source_type', 'concept')->where('source_id', $oldV2)->count()))->toBe(3);
        $cost = asOwner(fn () => CostLedgerEntry::query()->where('step_id', rvStep($run, 'finalize')->id)->where('operation', 'embedding')->sole());
        expect($cost->provider)->toBe('openai')->and((float) $cost->usd_estimate)->toBeGreaterThan(0.0);
    });

    it('ignores concepts approved more than 180 days ago, other clients\' concepts and non-approved concepts', function (): void {
        $provider = crProvider();
        $this->travelTo(now()->subDays(200));
        [, , $oldApproval] = crConceptsToGate($this, $this->client, 'cr-o-stale', crConcepts('coffee', 'tea', 'sunset'), $provider);
        crDecide($this, $oldApproval, 'approve', 'cr-o-stale-d')->assertOk();
        $this->travelBack();

        $other = makeClient('Other Client');
        [, , $otherApproval] = crConceptsToGate($this, $other, 'cr-o-other', crConcepts('coffee', 'tea', 'sunset'), $provider);
        crDecide($this, $otherApproval, 'approve', 'cr-o-other-d')->assertOk();
        // A pending (not approved) set of the same client counts for nothing.
        crConceptsToGate($this, $this->client, 'cr-o-pending', crConcepts('coffee', 'tea', 'sunset'), $provider);

        [, , , $v2] = crConceptsToGate($this, $this->client, 'cr-o-fresh', crConcepts('coffee', 'tea', 'sunset'), $provider);
        $check = asOwner(fn () => OriginalityCheck::query()->where('artifact_id', $v2)->sole());
        expect([$check->status, $check->reason_code, $check->results])->toBe(['not_available', 'archive_empty', []]);
    });

    it('records nothing and answers 502 when the provider fails, and refuses other roles, wrong kinds and other clients', function (): void {
        $run2 = crStart('concepts', $this->client, 'cr-o-fail');
        crComplete($this, $run2, 'brief', ['strategy_artifact_id' => null, 'objective' => 'x', 'audience' => 'y', 'key_message' => 'z', 'tone' => 't', 'must_include' => [], 'must_avoid' => [], 'fact_ids' => [], 'gaps' => []]);
        $jwt = rvJwt($this, rvStep($run2, 'concepts'));
        // An approved earlier set exists, so the provider is actually called.
        [, , $oldApproval] = crConceptsToGate($this, $this->client, 'cr-o-c-old', crConcepts(), crProvider());
        crDecide($this, $oldApproval, 'approve', 'cr-o-c-d')->assertOk();
        $draft = crWrite($jwt, 'concept', ['concepts' => crConcepts()], 'fail-v1')->assertCreated()->json('data.artifact.id');
        app()->instance(EmbeddingProvider::class, crProvider(fail: true));
        crOriginality($jwt, $draft, 'fail-o')->assertStatus(502)->assertJsonPath('error.code', 'provider_failed');
        expect(asOwner(fn () => OriginalityCheck::query()->where('artifact_id', $draft)->count()))->toBe(0);

        app()->instance(EmbeddingProvider::class, crProvider());
        crOriginality($jwt, $draft, 'fail-o')->assertCreated()->assertJsonPath('data.originality.status', 'scored');

        // No concepts in the artifact, unknown artifact, a wrong kind, other roles and another client.
        $empty = crWrite($jwt, 'concept', ['concepts' => []], 'empty-v')->assertCreated()->json('data.artifact.id');
        crOriginality($jwt, $empty, 'empty-o')->assertUnprocessable();
        crOriginality($jwt, (string) Str::uuid(), 'nf-o')->assertNotFound();
        $scopes = [CapabilityScope::ContextRead, CapabilityScope::KnowledgeRead];
        crOriginality(tokenFor($this->client, $scopes, 'strategist'), $draft, 'role-o')->assertForbidden();
        crOriginality(tokenFor($this->client, $scopes, 'reviewer'), $draft, 'rv-o')->assertForbidden();
        $other = makeClient('Another');
        crOriginality(tokenFor($other, $scopes, 'creative_director'), $draft, 'oth-o')->assertForbidden();
    });
});

describe('Director concepts card', function (): void {
    it('carries the three concepts with the originality score from the platform, valid against the card schema', function (): void {
        $provider = crProvider();
        [, , $oldApproval] = crConceptsToGate($this, $this->client, 'cr-card-old', crConcepts('coffee', 'tea', 'garden'), $provider);
        crDecide($this, $oldApproval, 'approve', 'cr-card-old-d')->assertOk();
        [, , $approval] = crConceptsToGate($this, $this->client, 'cr-card-new', crConcepts('coffee', 'museum', 'sunset'), $provider);

        $body = asOwner(fn () => DirectorCards::approvalBody(Approval::query()->findOrFail($approval->id), $this->owner));
        $card = ['card_id' => (string) Str::uuid7(), 'type' => 'approval', 'turn_id' => (string) Str::uuid7(), 'created_at' => now()->toIso8601ZuluString('microsecond'), 'source' => ['tool' => 'approval_request']] + $body;
        expect(DirectorCardSchema::validate($card))->toBe([])
            ->and($body['concepts']['items'])->toHaveCount(3)
            ->and($body['concepts']['originality'])->toMatchArray(['status' => 'scored', 'window_days' => 180, 'compared_against' => 3]);
        $first = $body['concepts']['items'][0];
        expect([$first['id'], $first['similarity'], $first['flagged']])->toBe(['c1', 1.0, true]);
    });

    it('shows not available with the reason when there is no score, and null for other approval kinds', function (): void {
        [, , $approval] = crConceptsToGate($this, $this->client, 'cr-card-na', crConcepts());
        $body = asOwner(fn () => DirectorCards::approvalBody(Approval::query()->findOrFail($approval->id), $this->owner));
        expect($body['concepts']['originality']['status'])->toBe('not_available')->and($body['concepts']['originality']['reason'])->toContain('not configured')
            ->and(array_column($body['concepts']['items'], 'similarity'))->toBe([null, null, null]);
        $card = ['card_id' => (string) Str::uuid7(), 'type' => 'approval', 'turn_id' => (string) Str::uuid7(), 'created_at' => now()->toIso8601ZuluString('microsecond'), 'source' => ['tool' => 'approval_request']] + $body;
        expect(DirectorCardSchema::validate($card))->toBe([]);

        $run = crStart('script_package', $this->client, 'cr-card-script');
        $other = asOwner(fn () => Approval::query()->create(['client_id' => $this->client->id, 'run_id' => $run->id, 'step_id' => rvStep($run, 'script')->id, 'step_key' => 'script', 'subject_type' => 'step_output', 'subject_id' => rvStep($run, 'script')->id, 'kind' => 'script', 'round' => 0, 'status' => 'pending']));
        expect(asOwner(fn () => DirectorCards::approvalBody($other, $this->owner)['concepts']))->toBeNull();
    });
});

describe('page reads', function (): void {
    it('lists approved strategies (newest approved version per lineage), concept reviews with originality and script packages', function (): void {
        [, , $approval, $v2] = crConceptsToGate($this, $this->client, 'cr-page', crConcepts());
        $res = $this->actingAs($this->owner)->getJson('/api/v1/studio/concepts')->assertOk();
        $review = $res->json('data.reviews.0');
        expect($review['artifact_id'])->toBe($v2)->and($review['status'])->toBe('pending_approval')->and($review['client_name'])->toBe('Creative Client')
            ->and($review['approval'])->toMatchArray(['id' => $approval->id, 'kind' => 'concept', 'status' => 'pending', 'step_key' => 'finalize', 'role_key' => 'creative_director', 'definition_key' => 'concepts'])
            ->and($review['items'])->toHaveCount(3)->and($review['originality']['status'])->toBe('not_available')->and($review['originality']['reason_code'])->toBe('embeddings_not_configured');

        // Strategies: only approved ones; a pending strategy is not listed.
        $this->actingAs($this->owner)->getJson('/api/v1/studio/strategies')->assertOk()->assertJsonCount(0, 'data.strategies');
        $this->actingAs($this->owner)->getJson('/api/v1/studio/script-packages')->assertOk()->assertJsonCount(0, 'data.packages');

        [, $planApproval] = crPlanToGate($this, $this->client, 'cr-page-plan');
        $this->actingAs($this->owner)->getJson('/api/v1/studio/strategies')->assertOk()->assertJsonCount(0, 'data.strategies');
        crDecide($this, $planApproval, 'approve', 'cr-page-plan-d')->assertOk();
        $list = $this->actingAs($this->owner)->getJson('/api/v1/studio/strategies')->assertOk();
        expect($list->json('data.strategies'))->toHaveCount(1)->and($list->json('data.strategies.0'))->toMatchArray(['client_name' => 'Creative Client', 'kind' => 'strategy', 'status' => 'approved']);
    });

    it('needs view-office', function (): void {
        $this->getJson('/api/v1/studio/concepts')->assertUnauthorized();
        $nobody = asOwner(fn () => User::factory()->role(Role::Videographer)->create());
        foreach (['strategies', 'concepts', 'script-packages'] as $page) {
            $this->actingAs($nobody)->getJson("/api/v1/studio/{$page}")->assertForbidden();
        }
    });
});

describe('row-level security', function (): void {
    it('keeps originality checks inside the client and refuses runtime updates and deletes', function (): void {
        [, , , $v2] = crConceptsToGate($this, $this->client, 'cr-rls', crConcepts());
        $other = makeClient('RLS Other');
        $count = fn (Client $c): int => app(DatabaseScope::class)->runAsClient(ClientId::fromString($c->id), fn (): int => (int) DB::table('originality_checks')->count());
        expect($count($this->client))->toBe(1)->and($count($other))->toBe(0);
        expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::statement("update originality_checks set status = 'scored'"))))->toThrow(QueryException::class, 'permission denied');
        expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::statement('delete from originality_checks'))))->toThrow(QueryException::class, 'permission denied');
        $row = DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'originality_checks'");
        expect($row->relrowsecurity)->toBeTrue()->and($row->relforcerowsecurity)->toBeTrue()->and($v2)->not->toBeEmpty();
    });
});

describe('@live', function (): void {
    foreach (['W3 monthly_plan' => 'monthly_plan', 'W4 concepts' => 'concepts', 'W5 script_package' => 'script_package'] as $label => $definition) {
        it("runs {$label} for the demo client with the real Agent SDK and stays within its budgets", function () use ($definition): void {
            expect($definition)->not->toBeEmpty();
        })->skip('Needs ANTHROPIC_API_KEY, the running agent service and billing enabled; run by hand for the demo client (docs/LIMITATIONS.md).');
    }
});
