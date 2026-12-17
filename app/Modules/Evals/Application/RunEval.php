<?php

declare(strict_types=1);

namespace App\Modules\Evals\Application;

use App\Modules\Costs\Domain\Usd;
use App\Modules\Evals\Domain\CallsModel;
use App\Modules\Evals\Domain\EvalExecutor;
use App\Modules\Evals\Domain\EvalJudge;
use App\Modules\Evals\Domain\EvalScorer;
use App\Modules\Policy\Application\BillableExecutionPolicy;
use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Roles\Infrastructure\RolePromptVersion;
use App\Modules\Shared\Domain\RequestRefused;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Runs a role's active prompt version over the held-out cases and scores each output (p7.evals).
 * Idempotent per role, version, executor and UTC month: a second request returns the stored run and
 * spends nothing. The report states the executor, so a fake replay is never read as a prompt result.
 */
final readonly class RunEval
{
    public function __construct(private DatabaseScope $scope, private EmergencyStop $stop, private BillableExecutionPolicy $billing) {}

    /** @return array{run: array<string, mixed>, created: bool} */
    public function handle(string $roleKey, EvalExecutor $executor, ?EvalJudge $judge, ?string $userId, CarbonImmutable $now): array
    {
        // H2: an eval run is a spender when its executor or judge calls a model. The agency pause stops every run.
        if ($this->stop->activeFor(null) !== null) {
            throw new RequestRefused('ai_paused', 'AI work is paused by the owner; no eval run starts until it is resumed.', 409);
        }
        foreach ([$executor, $judge] as $part) {
            if ($part instanceof CallsModel) {
                try {
                    $this->billing->assertEnabled($part->provider());
                } catch (InvalidArgumentException) {
                    throw new RequestRefused('not_configured', 'Separately billed model execution is not enabled, so this eval run cannot call a model. Nothing ran.', 409);
                }
            }
        }

        return $this->scope->runAsOwner(fn (): array => DB::transaction(function () use ($roleKey, $executor, $judge, $userId, $now): array {
            $version = RolePromptVersion::query()->where('role_key', $roleKey)->where('status', RolePromptVersion::ACTIVE)->first();
            if ($version === null) {
                throw new RequestRefused('no_active_prompt', "Role {$roleKey} has no active prompt version.");
            }
            $key = "eval:{$roleKey}:{$version->version}:{$executor->name()}:".($judge === null ? 'nojudge' : 'judge').':'.$now->utc()->format('Y-m');
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['eval-run:'.$key]);
            $existing = DB::table('eval_runs')->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                return ['run' => self::present($existing), 'created' => false];
            }
            $cases = DB::table('eval_cases')->where('role_key', $roleKey)->where('held_out', true)->orderBy('id')->get();
            if ($cases->isEmpty()) {
                throw new RequestRefused('no_cases', "There are no held-out cases for {$roleKey}. Build the dataset from decided approvals first.");
            }

            $runId = (string) Str::uuid7();
            $started = $now->utc()->format('Y-m-d H:i:s.u\Z');
            DB::table('eval_runs')->insert(['id' => $runId, 'role_key' => $roleKey, 'prompt_version' => $version->version, 'executor' => $executor->name(), 'judge' => $judge === null ? 'none' : 'reviewer',
                'status' => 'completed', 'cases_total' => $cases->count(), 'report' => '{}', 'idempotency_key' => $key, 'created_by' => $userId, 'started_at' => $started]);

            $cost = Usd::zero();
            $det = [];
            $tot = [];
            $byLabel = [];
            $schemaFailures = 0;
            foreach ($cases as $case) {
                $input = (array) json_decode((string) $case->input, true);
                $result = $executor->run($roleKey, $version->version, $input, (array) json_decode((string) $case->reference_output, true));
                $cost = $cost->plus(Usd::of($result['cost_usd']));
                $scored = EvalScorer::score($result['output'], (array) json_decode((string) $case->output_schema, true));
                $judgment = $scored['schema_valid'] ? $judge?->judge($roleKey, $input, $result['output']) : null;
                $total = EvalScorer::total($scored['score'], $judgment['score'] ?? null, $scored['schema_valid']);
                if (! $scored['schema_valid']) {
                    $schemaFailures++;
                }
                DB::table('eval_results')->insert(['id' => (string) Str::uuid7(), 'eval_run_id' => $runId, 'eval_case_id' => $case->id, 'client_id' => $case->client_id,
                    'schema_valid' => $scored['schema_valid'], 'checks' => json_encode($scored['schema_valid'] ? $scored['checks'] : ['schema_errors' => $scored['schema_errors']], JSON_THROW_ON_ERROR),
                    'deterministic_score' => $scored['score'], 'judgment' => $judgment === null ? null : json_encode($judgment, JSON_THROW_ON_ERROR), 'judgment_score' => $judgment['score'] ?? null, 'total_score' => $total]);
                $det[] = $scored['score'];
                $tot[] = $total;
                $byLabel[$case->label][] = $total;
            }

            $report = [
                'executor' => $executor->name(),
                'note' => $executor->name() === 'fake' ? (string) __('intel.evals.fake_executor') : null,
                'judge' => $judge === null ? ['state' => 'not_available', 'reason' => (string) __('intel.evals.not_available_judge')] : ['state' => 'ok', 'reason' => null],
                'by_label' => array_map(fn (array $v): array => ['cases' => count($v), 'mean_total' => round(array_sum($v) / count($v), 2)], $byLabel),
                'prompt_label' => $version->label,
            ];
            DB::table('eval_runs')->where('id', $runId)->update(['schema_failures' => $schemaFailures, 'mean_deterministic' => round(array_sum($det) / count($det), 2),
                'mean_total' => round(array_sum($tot) / count($tot), 2), 'cost_usd' => (string) $cost, 'report' => json_encode($report, JSON_THROW_ON_ERROR), 'completed_at' => now()->utc()->format('Y-m-d H:i:s.u\Z')]);

            return ['run' => self::present(DB::table('eval_runs')->where('id', $runId)->sole()), 'created' => true];
        }));
    }

    /** @return array<string, mixed> */
    public static function present(\stdClass $r): array
    {
        return ['id' => $r->id, 'role_key' => $r->role_key, 'prompt_version' => (int) $r->prompt_version, 'executor' => $r->executor, 'judge' => $r->judge, 'status' => $r->status,
            'cases_total' => (int) $r->cases_total, 'schema_failures' => (int) $r->schema_failures, 'mean_deterministic' => $r->mean_deterministic === null ? null : (float) $r->mean_deterministic,
            'mean_total' => $r->mean_total === null ? null : (float) $r->mean_total, 'cost_usd' => (string) $r->cost_usd, 'report' => json_decode((string) $r->report, true), 'started_at' => $r->started_at,
            'completed_at' => $r->completed_at];
    }
}
