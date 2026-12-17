<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Console;

use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use Illuminate\Console\Command;

/** `php artisan orbit:workflows:load`: database/workflows/*.json and database/workflows/ask/*.json into workflow_definitions. */
final class LoadWorkflowDefinitionsCommand extends Command
{
    protected $signature = 'orbit:workflows:load';

    protected $description = 'Validate and load workflow definitions from database/workflows';

    public function handle(LoadWorkflowDefinitions $load, DatabaseScope $scope): int
    {
        $report = $scope->runAsOwner(fn (): array => $load->handleAll());
        $this->line(json_encode(['msg' => 'workflow definitions', ...$report], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
