<?php

declare(strict_types=1);

namespace App\Modules\Evals\Domain;

/** The Reviewer judgment of an eval output (0 to 100 with a short reason). Not wired to a run yet. */
interface EvalJudge
{
    /**
     * @param  array<string, mixed>  $input
     * @return array{score: float, verdict: string, reason: string}|null
     */
    public function judge(string $roleKey, array $input, mixed $output): ?array;
}
