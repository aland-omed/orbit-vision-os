<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Application\CacheAudit;
use App\Modules\Costs\Application\ReconcileUsage;
use App\Modules\Costs\Domain\UsageReportSource;
use App\Modules\Evals\Application\BuildEvalDataset;
use App\Modules\Evals\Application\MonthlyEvals;
use App\Modules\Evals\Application\RunEval;
use App\Modules\Evals\Domain\EvalExecutor;
use App\Modules\Evals\Domain\EvalJudge;
use App\Modules\Evals\Infrastructure\FakeReplayExecutor;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Infrastructure\Lesson;
use App\Modules\Lessons\Application\IngestLessonRuns;
use App\Modules\Lessons\Infrastructure\LessonCandidate;
use App\Modules\Research\Application\SharedResearchCache;
use App\Modules\Roles\Application\LoadRolePrompts;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Domain\RequestRefused;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\BuildContextPack;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-03 09:00:00');
    app(LoadWorkflowDefinitions::class)->handleAll();
    app(LoadRolePrompts::class)->handle();
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create(['name' => 'Owner']));
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** Starts an ask_researcher run, completes its step with $output and records a decided approval. */
function lsDecided(Client $client, string $status, ?string $reason, ?array $output = null, string $kind = 'concept'): array
{
    $run = app(StartWorkflowRun::class)->handle('ask_researcher', $client, ['kind' => 'ask', 'question' => 'q'], 'ls:'.Str::uuid7(), 'system');
    $out = $output ?? ['answer' => 'A sourced answer.', 'sources' => [['kind' => 'url', 'ref' => 'https://gov.krd/a', 'fetched_at' => '2026-11-02T10:00:00Z']], 'confidence' => 'medium'];

    return asOwner(function () use ($run, $client, $status, $reason, $out, $kind): array {
        $step = RunStep::query()->where('run_id', $run->id)->firstOrFail();
        DB::table('run_steps')->where('id', $step->id)->update(['status' => 'completed', 'output' => json_encode(['summary_for_next_role' => 's', 'output' => $out, 'evidence' => [], 'confidence' => 'medium', 'open_questions' => [], 'requests' => []])]);
        $id = (string) Str::uuid7();
        DB::table('approvals')->insert(['id' => $id, 'client_id' => $client->id, 'run_id' => $run->id, 'step_id' => $step->id, 'step_key' => $step->key, 'subject_type' => 'step_output',
            'subject_id' => $step->id, 'kind' => $kind, 'status' => $status, 'reason_code' => $reason, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            'decided_by' => test()->owner->id]);

        return ['approval' => $id, 'step' => $step->id, 'run' => $run];
    });
}

describe('lessons', function (): void {
    it('proposes a candidate only from three or more decided approvals sharing a reason, linking every one', function (): void {
        $c = makeClient('Lesson Client');
        $ids = [];
        foreach ([1, 2, 3] as $_) {
            $ids[] = lsDecided($c, 'rejected', 'off_brand')['approval'];
        }
        lsDecided($c, 'rejected', 'wrong_timing');
        lsDecided($c, 'approved', null);
        $r = $this->withHeader('Idempotency-Key', 'les:gen-0001')->postJson("/api/v1/clients/{$c->id}/lesson-candidates/generate")->assertOk()->json('data');
        expect($r['created'])->toBe(1)->and($r['metrics']['state'])->toBe('not_available');
        $cands = $this->getJson("/api/v1/clients/{$c->id}/lesson-candidates")->json('data.candidates');
        expect($cands)->toHaveCount(1)->and($cands[0]['kind'])->toBe('avoid')->and($cands[0]['status'])->toBe('candidate')->and($cands[0]['origin'])->toBe('rejections')
            ->and(array_column($cands[0]['evidence'], 'ref'))->toEqualCanonicalizing($ids)->and($cands[0]['title'])->toContain('off brand')->and($cands[0]['confidence'])->toBeGreaterThan(0)->toBeLessThan(1);
        // A fresh call refreshes, never duplicates.
        $this->withHeader('Idempotency-Key', 'les:gen-0002')->postJson("/api/v1/clients/{$c->id}/lesson-candidates/generate")->assertOk()->assertJsonPath('data.created', 0)->assertJsonPath('data.refreshed', 1);
    });

    it('reports patterns per client', function (): void {
        $c = makeClient('Pattern Client');
        $other = makeClient('Other');
        foreach (['off_brand', 'off_brand', 'weak_evidence'] as $reason) {
            lsDecided($c, 'rejected', $reason);
        }
        lsDecided($c, 'approved', null);
        lsDecided($other, 'rejected', 'off_brief');
        $p = $this->getJson("/api/v1/clients/{$c->id}/feedback/patterns")->assertOk()->json('data');
        expect($p['approvals'])->toBe(['total' => 4, 'approved' => 1, 'rejected' => 3, 'revise_requested' => 0])
            ->and($p['rejection_reasons'][0])->toBe(['reason_code' => 'off_brand', 'count' => 2, 'share' => 0.67]);
    });

    it('reaches context packs only after the owner accepts, and rejected or suspected never do', function (): void {
        $c = makeClient('Pack Client');
        foreach ([1, 2, 3] as $_) {
            lsDecided($c, 'rejected', 'off_brand');
        }
        $this->withHeader('Idempotency-Key', 'les:gen-0003')->postJson("/api/v1/clients/{$c->id}/lesson-candidates/generate")->assertOk();
        $id = $this->getJson("/api/v1/clients/{$c->id}/lesson-candidates")->json('data.candidates.0.id');
        asOwner(fn () => Lesson::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $c->id, 'title' => 'Suspected one', 'body' => 'b', 'kind' => 'do', 'status' => 'suspected',
            'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]));

        $pack = function () use ($c): array {
            $run = app(StartWorkflowRun::class)->handle('ask_researcher', $c, ['kind' => 'ask', 'question' => 'q'], 'pk:'.Str::uuid7(), 'system');

            return asOwner(function () use ($run): array {
                $step = RunStep::query()->where('run_id', $run->id)->firstOrFail();

                return app(BuildContextPack::class)->handle($step, app(WorkflowDefinitions::class)->stepFor($step))->content;
            });
        };
        $before = $pack();
        expect($before['knowledge']['lessons'])->toBe([])->and($before['knowledge']['coverage']['lessons'])->toBe('approved_only');

        $this->withHeader('Idempotency-Key', 'les:acc-0001')->postJson("/api/v1/clients/{$c->id}/lesson-candidates/{$id}/accept", ['title' => 'Check the brand kit first'])->assertOk()
            ->assertJsonPath('data.candidate.status', 'accepted');
        $after = $pack()['knowledge']['lessons'];
        expect($after)->toHaveCount(1)->and($after[0]['title'])->toBe('Check the brand kit first');
        $lesson = asOwner(fn () => Lesson::query()->findOrFail($after[0]['id']));
        expect($lesson->status)->toBe('approved')->and($lesson->approved_by)->toBe($this->owner->id)->and($lesson->source_ref)->toBe('candidate:'.$id);
        // Decided candidates are immutable.
        $this->withHeader('Idempotency-Key', 'les:rej-0001')->postJson("/api/v1/clients/{$c->id}/lesson-candidates/{$id}/reject", ['note' => 'no'])->assertStatus(409)->assertJsonPath('error.code', 'already_decided');
    });

    it('keeps a rejected candidate out of packs and does not propose it again', function (): void {
        $c = makeClient('Reject Client');
        foreach ([1, 2, 3] as $_) {
            lsDecided($c, 'rejected', 'off_brand');
        }
        $this->withHeader('Idempotency-Key', 'les:gen-0004')->postJson("/api/v1/clients/{$c->id}/lesson-candidates/generate");
        $id = $this->getJson("/api/v1/clients/{$c->id}/lesson-candidates")->json('data.candidates.0.id');
        $this->withHeader('Idempotency-Key', 'les:rej-0002')->postJson("/api/v1/clients/{$c->id}/lesson-candidates/{$id}/reject", ['note' => 'Not true'])->assertOk()->assertJsonPath('data.candidate.status', 'rejected');
        $this->withHeader('Idempotency-Key', 'les:gen-0005')->postJson("/api/v1/clients/{$c->id}/lesson-candidates/generate")->assertJsonPath('data.created', 0);
        expect(asOwner(fn () => Lesson::query()->where('client_id', $c->id)->count()))->toBe(0);
    });

    it('ingests model candidates only with evidence that exists for the same client, and caps confidence', function (): void {
        $c = makeClient('Model Client');
        $other = makeClient('Other Client');
        $mine = lsDecided($c, 'rejected', 'off_brand');
        $theirs = lsDecided($other, 'rejected', 'off_brand');
        $run = app(StartWorkflowRun::class)->handle('lessons', $c, ['kind' => 'manual'], 'lessons-run-1', 'system');
        asOwner(function () use ($run, $mine, $theirs): void {
            $cand = fn (string $title, array $refs, float $conf = 0.99): array => ['title' => $title, 'body' => 'b', 'kind' => 'avoid', 'confidence' => $conf, 'evidence' => $refs];
            $out = ['candidates' => [
                $cand('Grounded one', [['type' => 'approval', 'ref' => $mine['approval']]]),
                $cand('Grounded two', [['type' => 'approval', 'ref' => $mine['approval']], ['type' => 'step', 'ref' => $mine['step']]]),
                $cand('Leaks another client', [['type' => 'approval', 'ref' => $theirs['approval']]]),
                $cand('Made up', [['type' => 'approval', 'ref' => (string) Str::uuid()]]),
            ], 'coverage' => 'ok'];
            DB::table('run_steps')->where('run_id', $run->id)->update(['status' => 'completed', 'output' => json_encode(['summary_for_next_role' => 's', 'output' => $out, 'evidence' => [], 'confidence' => 'low', 'open_questions' => [], 'requests' => []])]);
            DB::table('workflow_runs')->where('id', $run->id)->update(['status' => 'completed']);
        });
        $r = app(IngestLessonRuns::class)->ingest(CarbonImmutable::now());
        expect($r)->toBe(['created' => 2, 'dropped' => 2]);
        app(IngestLessonRuns::class)->ingest(CarbonImmutable::now());
        $c2 = collect($this->getJson("/api/v1/clients/{$c->id}/lesson-candidates")->json('data.candidates'))->keyBy('title');
        expect($c2)->toHaveCount(2)->and($c2['Grounded one']['confidence'])->toBe(0.5)->and($c2['Grounded two']['confidence'])->toBe(0.8)->and($c2['Grounded one']['origin'])->toBe('model');
    });

    it('does not show one client\'s candidates to another client scope', function (): void {
        $a = makeClient('A');
        $b = makeClient('B');
        foreach ([1, 2, 3] as $_) {
            lsDecided($a, 'rejected', 'off_brand');
        }
        $this->withHeader('Idempotency-Key', 'les:gen-0006')->postJson("/api/v1/clients/{$a->id}/lesson-candidates/generate");
        $scope = app(DatabaseScope::class);
        expect($scope->runAsClient(ClientId::fromString($b->id), fn () => LessonCandidate::query()->count()))->toBe(0)
            ->and($scope->runAsClient(ClientId::fromString($a->id), fn () => LessonCandidate::query()->count()))->toBe(1);
    });
});

describe('evals', function (): void {
    function evCases(int $n = 24): void
    {
        $c = makeClient('Eval Client');
        foreach (range(1, $n) as $i) {
            $good = $i % 3 !== 0;
            // Every third archived rejection holds a placeholder answer and no source, so the checks can tell them apart.
            lsDecided($c, $good ? 'approved' : 'rejected', $good ? null : 'weak_evidence', $good ? null : ['answer' => 'TODO fill in', 'sources' => [], 'confidence' => 'low']);
        }
    }

    it('builds the dataset from decided approvals, idempotently, with a held-out share', function (): void {
        evCases();
        $first = app(BuildEvalDataset::class)->handle();
        expect($first['added'])->toBe(24);
        expect(app(BuildEvalDataset::class)->handle()['added'])->toBe(0);
        $held = asOwner(fn () => DB::table('eval_cases')->where('held_out', true)->count());
        expect($held)->toBeGreaterThan(0)->toBeLessThan(24);
        $res = $this->getJson('/api/v1/evals/dataset')->assertOk()->json('data.counts');
        expect(array_sum(array_column($res, 'cases')))->toBe(24);
    });

    it('runs a replay on held-out cases, scores them and is idempotent per month', function (): void {
        evCases();
        $this->withHeader('Idempotency-Key', 'ev:build-0001')->postJson('/api/v1/evals/dataset/build', [])->assertOk();
        $run = $this->withHeader('Idempotency-Key', 'ev:run-00001')->postJson('/api/v1/evals/runs', ['role' => 'researcher', 'executor' => 'fake', 'judge' => 'none'])->assertCreated()->json('data.run');
        expect($run['executor'])->toBe('fake')->and($run['report']['note'])->toContain('harness')->and($run['report']['judge']['state'])->toBe('not_available')
            ->and($run['cases_total'])->toBe((int) asOwner(fn () => DB::table('eval_cases')->where('held_out', true)->count()))->and($run['schema_failures'])->toBe(0);
        $labels = $run['report']['by_label'];
        if (isset($labels['approved'], $labels['rejected'])) {
            expect($labels['approved']['mean_total'])->toBeGreaterThan($labels['rejected']['mean_total']);
        }
        // Another key, same month: the stored run, nothing re-scored.
        $again = $this->withHeader('Idempotency-Key', 'ev:run-00002')->postJson('/api/v1/evals/runs', ['role' => 'researcher', 'executor' => 'fake', 'judge' => 'none'])->assertCreated()->json('data');
        expect($again['created'])->toBeFalse()->and($again['run']['id'])->toBe($run['id']);
        expect(asOwner(fn () => DB::table('eval_runs')->count()))->toBe(1);
        // The comparison marks a fake run as not comparable.
        $cmp = $this->getJson('/api/v1/evals/compare?role=researcher')->assertOk()->json('data.versions');
        expect($cmp)->toHaveCount(1)->and($cmp[0]['comparable'])->toBeFalse()->and($cmp[0]['schema_failure_rate'])->toEqual(0.0);
    });

    it('refuses the agent executor and the Reviewer judge as not available, and a role with no cases', function (): void {
        $this->withHeader('Idempotency-Key', 'ev:run-00003')->postJson('/api/v1/evals/runs', ['role' => 'researcher', 'executor' => 'agent', 'judge' => 'none'])->assertStatus(409)->assertJsonPath('error.code', 'not_available');
        $this->withHeader('Idempotency-Key', 'ev:run-00004')->postJson('/api/v1/evals/runs', ['role' => 'researcher', 'executor' => 'fake', 'judge' => 'reviewer'])->assertStatus(409)->assertJsonPath('error.code', 'not_available');
        $this->withHeader('Idempotency-Key', 'ev:run-00005')->postJson('/api/v1/evals/runs', ['role' => 'researcher', 'executor' => 'fake', 'judge' => 'none'])->assertStatus(409)->assertJsonPath('error.code', 'no_cases');
    });

    it('scores schema failures zero and blends a judgment 60/40', function (): void {
        evCases(30);
        app(BuildEvalDataset::class)->handle();
        $broken = new class implements EvalExecutor
        {
            public function name(): string
            {
                return 'fake';
            }

            public function run(string $roleKey, int $promptVersion, array $input, array $referenceOutput): array
            {
                return ['output' => ['answer' => 'no confidence field'], 'cost_usd' => '0.0000'];
            }
        };
        $judge = new class implements EvalJudge
        {
            public function judge(string $roleKey, array $input, mixed $output): ?array
            {
                return ['score' => 50.0, 'verdict' => 'revise', 'reason' => 'meh'];
            }
        };
        $r = app(RunEval::class)->handle('researcher', $broken, null, null, CarbonImmutable::now())['run'];
        expect($r['schema_failures'])->toBe($r['cases_total'])->and($r['mean_total'])->toBe(0.0);
        $r2 = app(RunEval::class)->handle('researcher', new FakeReplayExecutor, $judge, null, CarbonImmutable::now())['run'];
        $rows = asOwner(fn () => DB::table('eval_results')->where('eval_run_id', $r2['id'])->where('schema_valid', true)->get());
        expect($rows)->not->toBeEmpty();
        foreach ($rows as $row) {
            expect((float) $row->judgment_score)->toBe(50.0)->and((float) $row->total_score)->toBe(round(0.6 * (float) $row->deterministic_score + 20.0, 2));
        }
    });

    it('computes reliability per role from persisted rows', function (): void {
        $c = makeClient('Rel Client');
        $one = lsDecided($c, 'approved', null);
        asOwner(fn () => DB::table('run_steps')->where('id', $one['step'])->update(['error' => json_encode(['class' => 'invalid_output'])]));
        $two = lsDecided($c, 'approved', null);
        asOwner(fn () => DB::table('run_steps')->where('id', $two['step'])->update(['max_budget_usd' => '0.5', 'cost_usd' => '0.9']));
        $rows = $this->getJson('/api/v1/evals/reliability?from=2026-10-01&to=2026-11-04')->assertOk()->json('data.roles');
        $researcher = collect($rows)->firstWhere('role_key', 'researcher');
        expect($researcher['steps'])->toBe(2)->and($researcher['schema_failures'])->toBe(1)->and($researcher['budget_overruns'])->toBe(1)->and($researcher['denials'])->toBe(0);
    });

    it('the monthly job replays once per role and month', function (): void {
        evCases();
        app(MonthlyEvals::class)->handle(CarbonImmutable::now());
        app(MonthlyEvals::class)->handle(CarbonImmutable::now());
        expect(asOwner(fn () => DB::table('eval_runs')->count()))->toBe(1)->and(asOwner(fn () => DB::table('eval_runs')->value('executor')))->toBe('fake');
    });
});

describe('cost optimization', function (): void {
    it('reports spend per role and model with the cache hit ratio, as estimates', function (): void {
        $c = makeClient('Cost Client');
        $x = lsDecided($c, 'approved', null);
        asOwner(function () use ($x, $c): void {
            DB::table('cost_ledger')->insert(['id' => (string) Str::uuid7(), 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'operation' => 'step', 'input_tokens' => 100, 'output_tokens' => 50,
                'cache_read_tokens' => 300, 'cache_write_tokens' => 100, 'images' => 0, 'usd_estimate' => '0.250000', 'run_id' => $x['run']->id, 'step_id' => $x['step'], 'client_id' => $c->id,
                'idempotency_key' => 'cl-'.Str::uuid7(), 'occurred_at' => now()]);
        });
        $r = $this->getJson('/api/v1/costs/by-role')->assertOk()->json('data');
        expect($r['roles'][0])->toMatchArray(['role_key' => 'researcher', 'model' => 'claude-sonnet-5-5', 'steps' => 1, 'usd_estimate' => '0.250000', 'cache_hit_ratio' => 0.6, 'estimate' => true]);
    });

    it('reconciles weekly, flags drift, never marks an unconfigured provider reconciled, and repeats safely', function (): void {
        $c = makeClient('Recon Client');
        $x = lsDecided($c, 'approved', null);
        asOwner(fn () => DB::table('cost_ledger')->insert(['id' => (string) Str::uuid7(), 'provider' => 'anthropic', 'model' => 'm', 'operation' => 'step', 'input_tokens' => 1, 'output_tokens' => 1,
            'cache_read_tokens' => 0, 'cache_write_tokens' => 0, 'images' => 0, 'usd_estimate' => '10.000000', 'run_id' => $x['run']->id, 'step_id' => $x['step'], 'client_id' => $c->id,
            'idempotency_key' => 'rc-'.Str::uuid7(), 'occurred_at' => '2026-11-04 10:00:00+00']));
        // Default adapter: not configured, so nothing reconciled.
        $job = app(ReconcileUsage::class);
        expect(array_column($job->reconcile(CarbonImmutable::now()), 'status'))->toBe(['not_configured', 'not_configured']);
        expect(DB::table('cost_reconciliations')->whereIn('status', ['reconciled', 'drift'])->count())->toBe(0);

        CarbonImmutable::setTestNow('2026-11-10 07:00:00');
        $fake = new class implements UsageReportSource
        {
            public function report(string $provider, CarbonImmutable $from, CarbonImmutable $to): array
            {
                return $provider === 'anthropic' ? ['state' => 'ok', 'usd' => '12.500000'] : ['state' => 'ok', 'usd' => '0.100000'];
            }
        };
        app()->instance(UsageReportSource::class, $fake);
        $job = app(ReconcileUsage::class);
        expect(array_column($job->reconcile(CarbonImmutable::now()), 'status'))->toBe(['drift', 'reconciled']);
        expect(array_column($job->reconcile(CarbonImmutable::now()), 'status'))->toBe(['drift', 'reconciled']); // repeat: stored rows, no duplicates
        expect(DB::table('cost_reconciliations')->count())->toBe(4);
        $rows = $this->getJson('/api/v1/costs/reconciliations')->assertOk()->json('data.reconciliations');
        $drift = collect($rows)->firstWhere('status', 'drift');
        expect($drift['provider'])->toBe('anthropic')->and($drift['drift_usd'])->toBe('2.500000')->and($drift['drift_ratio'])->toBe('0.2500');
    });

    it('caches public pages across clients with the original fetch time and refuses anything else', function (): void {
        Storage::fake('local');
        $cache = app(SharedResearchCache::class);
        $now = CarbonImmutable::now();
        $url = 'https://www.rudaw.net/english/business/1';
        expect($cache->lookup($url))->toBeNull();
        expect($cache->store($url, $url, $now->subMinutes(2), 'Page text')['stored'])->toBeTrue();
        $hit = $cache->lookup($url);
        expect($hit['content_text'])->toBe('Page text')->and($hit['fetched_at'])->toStartWith('2026-11-03T08:58:00')->and($hit['trust_tier'])->toBe('press');
        // A fresh entry is kept; reuse does not move its fetch time.
        expect($cache->store($url, $url, $now, 'Other text')['stored'])->toBeFalse();
        expect($cache->lookup($url)['fetched_at'])->toStartWith('2026-11-03T08:58:00');
        // Expired entries are not served.
        expect($cache->lookup($url, $now->addHours(25)))->toBeNull();
        // Refusals: query strings, off-policy hosts, http, stale fetches, tampered storage.
        foreach (['https://www.rudaw.net/x?user=1', 'https://example.com/x', 'http://rudaw.net/x'] as $bad) {
            expect(fn () => $cache->store($bad, $bad, $now, 't'))->toThrow(RequestRefused::class);
        }
        expect(fn () => $cache->store('https://rudaw.net/old', 'https://rudaw.net/old', $now->subHour(), 't'))->toThrow(RequestRefused::class);
        $ref = DB::table('research_cache')->value('content_ref');
        Storage::disk('local')->put($ref, 'tampered');
        expect($cache->lookup($url))->toBeNull();
    });

    it('audits routing: the radar classify step runs on the cheap model', function (): void {
        expect(app(CacheAudit::class)->misroutedClassifiers())->toBe([]);
        config(['orbit.routing.classification_model' => 'claude-opus-5-5']);
        expect(app(CacheAudit::class)->misroutedClassifiers())->toBe(['weekly_radar.classify (claude-haiku-5-5)']);
    });

    it('builds context packs with the stable prefix first', function (): void {
        $c = makeClient('Prefix Client');
        $run = app(StartWorkflowRun::class)->handle('ask_researcher', $c, ['kind' => 'ask', 'question' => 'q'], 'pf:'.Str::uuid7(), 'system');
        $content = asOwner(function () use ($run): array {
            $step = RunStep::query()->where('run_id', $run->id)->firstOrFail();

            return app(BuildContextPack::class)->handle($step, app(WorkflowDefinitions::class)->stepFor($step))->content;
        });
        expect(array_keys($content))->toBe(['client', 'knowledge', 'contract', 'run', 'step', 'untrusted']);
        $audit = CacheAudit::auditPack($content);
        expect($audit['ordered'])->toBeTrue()->and($audit['first_volatile'])->toBe('run');
        $report = app(CacheAudit::class)->run();
        expect($report['packs']['unordered'])->toBe(0)->and($report['prompts'])->not->toBeEmpty();
    });
});
