<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Workflows\Domain\ScheduledJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * The one-minute schedule used by the p0.recovery proof (disabled unless ORBIT_PROOF_SCHEDULE=1).
 * Its only effect is the `schedule_runs` row RunSchedule writes for it, plus a log line.
 */
final class ProofScheduleTick implements ScheduledJob
{
    public function handle(CarbonImmutable $occurrence): void
    {
        Log::info('proof schedule tick', ['occurrence_at' => $occurrence->toIso8601ZuluString()]);
    }
}
