<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Application;

use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\DB;

/**
 * The next attempt of a gated step after a revision: a queued `run_steps` row whose dependency edges are copied from
 * the step, and the step's dependents move to it so they wait for the revised output. Used by the owner's revise
 * decision and by the automatic QA revision.
 */
final class QueueRevisionAttempt
{
    public function handle(RunStep $step): RunStep
    {
        $attempt = (int) RunStep::query()->where('run_id', $step->run_id)->where('key', $step->key)->max('attempt') + 1;
        $retry = RunStep::query()->create([
            'run_id' => $step->run_id,
            'client_id' => $step->client_id,
            'key' => $step->key,
            'role_key' => $step->role_key,
            'status' => StepStatus::Queued->value,
            'attempt' => $attempt,
            'input_hash' => $step->input_hash,
            'prompt_version' => $step->prompt_version,
            'consultation_id' => $step->consultation_id,
            'parallel_group' => $step->parallel_group,
        ]);
        DB::insert('insert into step_dependencies (step_id, depends_on_step_id) select ?, depends_on_step_id from step_dependencies where step_id = ?', [$retry->id, $step->id]);
        DB::update('update step_dependencies set depends_on_step_id = ? where depends_on_step_id = ?', [$retry->id, $step->id]);

        return $retry;
    }
}
