<?php

declare(strict_types=1);

namespace App\Modules\Evals\Domain;

/**
 * Produces the output a role's prompt version gives for an eval case's input. `fake` replays the
 * archived output (it tests the harness); `agent` would run the prompt through the agent service
 * and is not built (docs/LIMITATIONS.md).
 */
interface EvalExecutor
{
    public function name(): string;

    /**
     * @param  array<string, mixed>  $input  the case input (trigger and step brief)
     * @param  array<string, mixed>  $referenceOutput  the archived output, which only the fake may use
     * @return array{output: mixed, cost_usd: string}
     */
    public function run(string $roleKey, int $promptVersion, array $input, array $referenceOutput): array;
}
