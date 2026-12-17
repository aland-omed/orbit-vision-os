<?php

declare(strict_types=1);

namespace App\Modules\Metrics;

use App\Modules\Metrics\Console\IngestDueCommand;
use App\Modules\Metrics\Console\LoadFixtureCommand;
use App\Modules\Metrics\Http\AnalyticsController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class MetricsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->commands([IngestDueCommand::class, LoadFixtureCommand::class]);
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/clients/{client}')->whereUuid('client')->group(function (): void {
            Route::get('analytics', [AnalyticsController::class, 'show']);
        });
    }
}
