<?php

declare(strict_types=1);

namespace App\Modules\Evals\Infrastructure;

use App\Modules\Evals\Domain\EvalExecutor;

/** Replays the archived output. Costs nothing and measures the harness, never a prompt. */
final class FakeReplayExecutor implements EvalExecutor
{
    public function name(): string
    {
        return 'fake';
    }

    public function run(string $roleKey, int $promptVersion, array $input, array $referenceOutput): array
    {
        return ['output' => $referenceOutput, 'cost_usd' => '0.0000'];
    }
}
