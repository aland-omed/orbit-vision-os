<?php

declare(strict_types=1);

namespace App\Modules\Roles\Console;

use App\Modules\Roles\Application\LoadRolePrompts;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Console\Command;

/** `php artisan orbit:roles:load`: database/roles into `roles` and `role_prompt_versions`. */
final class LoadRolePromptsCommand extends Command
{
    protected $signature = 'orbit:roles:load';

    protected $description = 'Validate and load runtime roles and their prompt versions from database/roles';

    public function handle(LoadRolePrompts $load, DatabaseScope $scope): int
    {
        $report = $scope->runAsOwner(fn (): array => $load->handle());
        $this->line(json_encode(['msg' => 'role prompts', ...$report], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
