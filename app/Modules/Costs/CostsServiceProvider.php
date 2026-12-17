<?php

declare(strict_types=1);

namespace App\Modules\Costs;

use App\Modules\Costs\Console\CacheAuditCommand;
use App\Modules\Costs\Console\RunCostReportCommand;
use App\Modules\Costs\Domain\UsageReportSource;
use App\Modules\Costs\Http\CostController;
use App\Modules\Costs\Http\CostReportController;
use App\Modules\Costs\Infrastructure\UnbuiltUsageReportSource;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class CostsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(UsageReportSource::class, UnbuiltUsageReportSource::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CacheAuditCommand::class, RunCostReportCommand::class]);
        }
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::get('costs', [CostController::class, 'index']);
            Route::get('costs/by-role', [CostReportController::class, 'byRole']);
            Route::get('costs/reconciliations', [CostReportController::class, 'reconciliations']);
        });
    }
}
