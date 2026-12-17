<?php

declare(strict_types=1);

namespace App\Modules\Evals\Application;

use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Snapshots decided work into `eval_cases`: the step output of every approval the owner approved or
 * rejected (a revision request is not a final verdict). Idempotent per source step. One case in five,
 * chosen by a hash of the step id, is held out; held-out cases are the only ones a prompt version is
 * scored on, so a prompt tuned on the other four is not graded on what it saw.
 */
final readonly class BuildEvalDataset
{
    public function __construct(private DatabaseScope $scope, private WorkflowDefinitions $definitions) {}

    public static function heldOut(string $stepId): bool
    {
        return hexdec(substr(hash('sha256', $stepId), 0, 8)) % 5 === 0;
    }

    /** @return array{added: int, skipped_no_schema: int, skipped_no_output: int} */
    public function handle(?string $role = null): array
    {
        return $this->scope->runAsOwner(function () use ($role): array {
            $out = ['added' => 0, 'skipped_no_schema' => 0, 'skipped_no_output' => 0];
            $approvals = DB::table('approvals')->whereIn('status', ['approved', 'rejected'])->where('subject_type', 'step_output')->whereNotNull('client_id')->orderBy('decided_at')->orderBy('id')->get();
            foreach ($approvals as $approval) {
                $step = RunStep::query()->where('id', $approval->subject_id)->first();
                if ($step === null || ($role !== null && $step->role_key !== $role)) {
                    continue;
                }
                $output = $step->output['output'] ?? null;
                if (! is_array($output)) {
                    $out['skipped_no_output']++;

                    continue;
                }
                try {
                    $definition = $this->definitions->stepFor($step);
                    $run = WorkflowRun::query()->findOrFail($step->run_id);
                } catch (Throwable) {
                    $out['skipped_no_schema']++;

                    continue;
                }
                $out['added'] += DB::table('eval_cases')->insertOrIgnore([
                    'id' => (string) Str::uuid7(), 'client_id' => $approval->client_id, 'source_step_id' => $step->id, 'approval_id' => $approval->id,
                    'role_key' => $step->role_key, 'definition_key' => $run->definition_key, 'step_key' => $step->key, 'label' => $approval->status,
                    'held_out' => self::heldOut($step->id), 'input' => json_encode(['trigger' => $run->trigger, 'brief' => $definition->brief], JSON_THROW_ON_ERROR),
                    'reference_output' => json_encode($output, JSON_THROW_ON_ERROR), 'output_schema' => json_encode($definition->outputSchema, JSON_THROW_ON_ERROR),
                    'created_at' => now()->utc()->format('Y-m-d H:i:s.u\Z'),
                ]);
            }

            return $out;
        });
    }

    /** @return list<array{role_key: string, label: string, held_out: bool, cases: int}> */
    public function counts(): array
    {
        return $this->scope->runAsOwner(fn (): array => array_values(DB::table('eval_cases')->selectRaw('role_key, label, held_out, count(*)::int as cases')->groupBy('role_key', 'label', 'held_out')
            ->orderBy('role_key')->orderBy('label')->orderBy('held_out')->get()->map(fn ($r): array => ['role_key' => $r->role_key, 'label' => $r->label, 'held_out' => (bool) $r->held_out, 'cases' => (int) $r->cases])->all()));
    }
}
