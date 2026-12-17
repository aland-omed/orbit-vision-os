<?php

declare(strict_types=1);

namespace App\Modules\Evals\Domain;

/**
 * Marker for an EvalExecutor or EvalJudge that calls a model (separately billed). RunEval refuses such a run
 * unless BillableExecutionPolicy is enabled for the provider named here, and always refuses it while AI is paused.
 */
interface CallsModel
{
    /** @return 'anthropic'|'openai' */
    public function provider(): string;
}
