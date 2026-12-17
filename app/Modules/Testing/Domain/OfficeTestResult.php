<?php

declare(strict_types=1);

namespace App\Modules\Testing\Domain;

/** What an office test action answers: the event it produced and the ids it touched. */
final readonly class OfficeTestResult
{
    public function __construct(public int $seq, public string $runId, public ?string $stepId = null) {}

    /** @return array{seq: int, run_id: string, step_id: string|null} */
    public function toArray(): array
    {
        return ['seq' => $this->seq, 'run_id' => $this->runId, 'step_id' => $this->stepId];
    }
}
