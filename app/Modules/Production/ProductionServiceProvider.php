<?php

declare(strict_types=1);

namespace App\Modules\Production;

use App\Modules\Production\Http\DashboardController;
use App\Modules\Production\Http\InternalProductionController;
use App\Modules\Production\Http\ProductionController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Capacity, assignments, the videographer and editor dashboards, footage and revision requests (Phase 4). */
final class ProductionServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::put('production/availability', [ProductionController::class, 'setAvailability']);
            Route::get('production/capacity', [ProductionController::class, 'capacity']);
            Route::post('clients/{client}/production/assignments', [ProductionController::class, 'assign'])->whereUuid('client');

            Route::prefix('production/assignments')->whereUuid('assignment')->group(function (): void {
                Route::get('/', [DashboardController::class, 'index']);
                Route::get('{assignment}', [DashboardController::class, 'show']);
                Route::post('{assignment}/accept', [DashboardController::class, 'accept']);
                Route::post('{assignment}/propose-date', [DashboardController::class, 'proposeDate']);
                Route::post('{assignment}/confirm-date', [DashboardController::class, 'confirmDate']);
                Route::post('{assignment}/messages', [DashboardController::class, 'message']);
                Route::put('{assignment}/shots/{shot}', [DashboardController::class, 'shot'])->where('shot', '[A-Za-z0-9_-]{1,40}');
                Route::put('{assignment}/workspace', [DashboardController::class, 'workspace']);
                Route::post('{assignment}/submit', [DashboardController::class, 'submit']);
                Route::post('{assignment}/footage', [DashboardController::class, 'uploadFootage']);
                Route::put('{assignment}/footage/{footage}/tags', [DashboardController::class, 'tags'])->whereUuid('footage');
                Route::get('{assignment}/footage/{footage}/thumbnail', [DashboardController::class, 'thumbnail'])->whereUuid('footage');
                Route::post('{assignment}/revision-requests', [DashboardController::class, 'revision']);
            });
        });
        Route::middleware(['api', 'capability:production:write'])->prefix('internal/v1')->group(function (): void {
            Route::post('production/assignments', [InternalProductionController::class, 'assign']);
            Route::get('production/capacity', [InternalProductionController::class, 'capacity']);
        });
    }
}
