<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Reports\Application\ReportWorkflow;
use App\Modules\Reports\Http\InternalReportController;
use App\Modules\Reports\Http\ReportController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class ReportsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ReportWorkflow::class], 'external_approval_effects');
    }

    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/clients/{client}')->whereUuid('client')->group(function (): void {
            Route::get('reports', [ReportController::class, 'index']);
            Route::post('reports', [ReportController::class, 'store']);
            Route::get('reports/{report}', [ReportController::class, 'show'])->whereUuid('report');
            Route::post('reports/{report}/submit', [ReportController::class, 'submit'])->whereUuid('report');
            Route::post('reports/{report}/pack', [ReportController::class, 'pack'])->whereUuid('report');
        });
        Route::middleware(['api', 'capability:ads:read'])->prefix('internal/v1')->group(function (): void {
            Route::get('reports/{month}', [InternalReportController::class, 'show'])->where('month', '\\d{4}-(0[1-9]|1[0-2])');
        });
    }
}
