<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Infrastructure;

use App\Modules\Approvals\Application\DirectorApprovalPolicy;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class ProcessDirectorAutonomy implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $uniqueFor = 60;

    public function handle(DatabaseScope $scope, DirectorApprovalPolicy $policy): void
    {
        $scope->runAsOwner(function () use ($policy): void {
            if (! $policy->active()) {
                return;
            }
            // The sweep performs no QA or model calls, only independent job dispatches.
            Approval::query()->where('status', 'pending')->whereIn('kind', ['plan', 'concept', 'script', 'graphic'])
                ->chunkById(100, function ($rows): void {
                    foreach ($rows as $row) {
                        ApproveInternalDraft::dispatch($row->id);
                    }
                });
            DrainProductionContinuations::dispatch();
        });
    }
}
