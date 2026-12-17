<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Costs\Domain\Usd;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Image spend against the per-step and per-run image budgets (docs/PRINCIPLES.md rule 7). Spend is read from the
 * cost ledger (every start of the step row counts), never from the agent's own count.
 * Per step: `run_steps.image_budget_usd`. Per run: `orbit.budgets.run_image_usd`, capped at the run's budget.
 */
final readonly class ImageBudgets
{
    public function __construct(private DatabaseScope $scope) {}

    /**
     * `*_spent` is what the ledger holds; `*_reserved` is the estimate of authorizations that are neither recorded,
     * released nor expired (ImageReservation). A new authorization must fit the limit after both.
     *
     * @return array{step_spent: Usd, step_reserved: Usd, step_limit: Usd, run_spent: Usd, run_reserved: Usd, run_limit: Usd}
     */
    public function state(RunStep $step): array
    {
        return $this->scope->runAsOwner(function () use ($step): array {
            $run = WorkflowRun::query()->findOrFail($step->run_id);
            $stepSpent = $this->sum('step_id', $step->id);
            $runSpent = $this->sum('run_id', $step->run_id);
            $stepReserved = $this->reserved('step_id', $step->id);
            $runReserved = $this->reserved('run_id', $step->run_id);
            $runCap = Usd::of((string) config('orbit.budgets.run_image_usd'));
            $runBudget = Usd::of((string) $run->budget_usd);

            return [
                'step_spent' => $stepSpent,
                'step_reserved' => $stepReserved,
                'step_limit' => Usd::of((string) $step->image_budget_usd),
                'run_spent' => $runSpent,
                'run_reserved' => $runReserved,
                'run_limit' => $runBudget->greaterThan($runCap) ? $runCap : $runBudget,
            ];
        });
    }

    private function sum(string $column, string $id): Usd
    {
        $total = DB::table('cost_ledger')->where($column, $id)->where('operation', 'like', 'image.%')->sum('usd_estimate');

        return Usd::of((string) $total);
    }

    private function reserved(string $column, string $id): Usd
    {
        $total = DB::table('image_reservations')->where($column, $id)->where('status', 'reserved')->where('expires_at', '>', CarbonImmutable::now())->sum('estimate_usd');

        return Usd::of((string) $total);
    }
}
