<?php

declare(strict_types=1);

namespace App\Modules\Ads;

use App\Modules\Ads\Application\AdChangeDecision;
use App\Modules\Ads\Http\AdsController;
use App\Modules\Ads\Http\InternalAdsController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class AdsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([AdChangeDecision::class], 'external_approval_effects');
    }

    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/clients/{client}')->whereUuid('client')->group(function (): void {
            Route::get('ads', [AdsController::class, 'index']);
            Route::post('ads/accounts', [AdsController::class, 'createAccount']);
            Route::put('ads/budgets', [AdsController::class, 'setBudget']);
            Route::post('ads/changes', [AdsController::class, 'proposeChange']);
            Route::post('ads/changes/{change}/apply', [AdsController::class, 'applyChange'])->whereUuid('change');
            Route::post('ads/changes/{change}/rollback', [AdsController::class, 'rollbackChange'])->whereUuid('change');
            Route::post('ads/{account}/read', [AdsController::class, 'readAccount'])->whereUuid('account');
        });
        Route::middleware(['api', 'capability:ads:read'])->prefix('internal/v1')->group(function (): void {
            Route::get('ads', [InternalAdsController::class, 'read']);
        });
        Route::middleware(['api', 'capability:ads:propose'])->prefix('internal/v1')->group(function (): void {
            Route::post('ads/changes', [InternalAdsController::class, 'propose']);
        });
    }
}
