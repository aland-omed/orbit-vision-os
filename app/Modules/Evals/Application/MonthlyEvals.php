<?php

declare(strict_types=1);

namespace App\Modules\Evals\Application;

use App\Modules\Evals\Infrastructure\FakeReplayExecutor;
use App\Modules\Shared\Domain\RequestRefused;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\ScheduledJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled `evals.monthly` (disabled by default). Refreshes the dataset, then runs every role that
 * has held-out cases. Only the replay executor exists, so this job never claims a prompt result:
 * the stored report says `executor: fake`. When the agent executor is built it replaces it here.
 * Idempotent per role and UTC month (RunEval).
 */
final readonly class MonthlyEvals implements ScheduledJob
{
    public function __construct(private DatabaseScope $scope, private BuildEvalDataset $dataset, private RunEval $run) {}

    public function handle(CarbonImmutable $occurrence): void
    {
        $this->dataset->handle();
        $roles = $this->scope->runAsOwner(fn (): array => DB::table('eval_cases')->where('held_out', true)->distinct()->orderBy('role_key')->pluck('role_key')->all());
        foreach ($roles as $role) {
            try {
                $this->run->handle((string) $role, new FakeReplayExecutor, null, null, $occurrence);
            } catch (RequestRefused $e) {
                Log::warning('monthly eval skipped a role', ['role' => $role, 'code' => $e->errorCode]);
            }
        }
    }
}
