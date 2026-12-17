<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use Carbon\CarbonImmutable;

/**
 * A job in `config('orbit.schedules')`, run by CatchUpSchedules through RunSchedule.
 *
 * Contract: delivery is at least once (a failed or abandoned occurrence is retried, up to three
 * attempts), so `handle()` must be idempotent per occurrence. It must also be short: dispatch the
 * real work (a workflow run, a queued job) and return within seconds, because neither the overlap
 * lock (2 minutes) nor the claim lease (15 minutes) is renewed while it runs.
 */
interface ScheduledJob
{
    public function handle(CarbonImmutable $occurrence): void;
}
