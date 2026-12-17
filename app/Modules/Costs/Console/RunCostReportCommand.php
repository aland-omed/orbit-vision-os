<?php

declare(strict_types=1);

namespace App\Modules\Costs\Console;

use App\Modules\Costs\Application\CostReports;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** `php artisan orbit:costs:run-report {definition}` (p7.cost_opt): measured mean cost per completed run, for before and after comparisons. */
final class RunCostReportCommand extends Command
{
    protected $signature = 'orbit:costs:run-report {definition : Workflow definition key, for example weekly_radar} {--since= : ISO date or time}';

    protected $description = 'Print the measured mean cost per completed run of a workflow definition (ledger estimate).';

    public function handle(CostReports $reports, DatabaseScope $scope): int
    {
        $since = $this->option('since');
        $at = is_string($since) && $since !== '' ? CarbonImmutable::parse($since) : null;
        $report = $scope->runAsOwner(fn (): array => $reports->runCost((string) $this->argument('definition'), $at));
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
