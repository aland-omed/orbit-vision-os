<?php

declare(strict_types=1);

namespace App\Modules\Occasions\Application;

use App\Modules\Knowledge\Infrastructure\Occasion;
use App\Modules\Occasions\Infrastructure\OccasionVerification;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\ScheduledJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Scheduled `occasions.verification` (monthly, no model spend): opens the yearly verification task
 * of every occasion whose last check is stale. One task per occasion and year (unique), so running
 * it twice, or catching up after sleep, opens nothing twice.
 */
final readonly class OpenVerificationTasks implements ScheduledJob
{
    public function __construct(private DatabaseScope $scope) {}

    public function handle(CarbonImmutable $occurrence): void
    {
        $this->open($occurrence);
    }

    public function open(CarbonImmutable $now): int
    {
        return $this->scope->runAsOwner(function () use ($now): int {
            $opened = 0;
            foreach (Occasion::query()->get() as $occasion) {
                if (! $occasion->isStale($now)) {
                    continue;
                }
                $created = OccasionVerification::query()->insertOrIgnore([
                    'id' => (string) Str::uuid7(), 'occasion_id' => $occasion->id, 'client_id' => $occasion->client_id, 'due_year' => (int) $now->format('Y'),
                    'status' => 'open', 'opened_at' => $now->utc()->format('Y-m-d H:i:s.u\Z'),
                ]);
                $opened += $created;
            }

            return $opened;
        });
    }
}
