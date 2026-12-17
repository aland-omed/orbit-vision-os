<?php

declare(strict_types=1);

namespace App\Modules\Events;

use App\Modules\Events\Console\ConsumeAgentEventsCommand;
use App\Modules\Events\Console\ReplayDeadAgentEventsCommand;
use App\Modules\Events\Http\DashboardController;
use App\Modules\Events\Http\OfficeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class EventsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::get('dashboard/counters', [DashboardController::class, 'counters']);
            Route::post('system/pause', [DashboardController::class, 'pause']);
            Route::post('system/resume', [DashboardController::class, 'resume']);
        });

        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/office')->group(function (): void {
            Route::get('snapshot', [OfficeController::class, 'snapshot']);
            Route::get('events', [OfficeController::class, 'events']);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([ConsumeAgentEventsCommand::class, ReplayDeadAgentEventsCommand::class]);
        }
    }
}
