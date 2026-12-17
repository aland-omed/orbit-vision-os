<?php

declare(strict_types=1);

namespace App\Modules\Roles;

use App\Modules\Roles\Console\LoadRolePromptsCommand;
use App\Modules\Roles\Http\RoleListController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Runtime roles and their versioned prompts (p1.roles_v0). `GET /api/v1/roles` (p2.history); prompts reach the agent in `step_start`. */
final class RolesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::get('roles', [RoleListController::class, 'index']);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([LoadRolePromptsCommand::class]);
        }
    }
}
