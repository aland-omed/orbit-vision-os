<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Infrastructure;

use App\Modules\Approvals\Application\AdvanceDirectorProduction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class DrainProductionContinuations implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $uniqueFor = 60;

    public function handle(AdvanceDirectorProduction $advance): void
    {
        if ($advance->handle() === 10) {
            self::dispatch();
        }
    }
}
