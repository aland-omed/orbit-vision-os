<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use App\Modules\Integrations\Http\IntegrationController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class IntegrationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::get('integrations', [IntegrationController::class, 'index']);
            Route::get('integrations/oauth/callback', [IntegrationController::class, 'callback']);
            Route::put('integrations/apps/{appKey}', [IntegrationController::class, 'recordApp']);
            Route::prefix('clients/{client}')->whereUuid('client')->group(function (): void {
                Route::post('integrations/{platform}/connect', [IntegrationController::class, 'connect']);
                Route::post('integrations/{platform}/test-account', [IntegrationController::class, 'testAccount']);
                Route::post('integrations/accounts/{account}/disconnect', [IntegrationController::class, 'disconnect'])->whereUuid('account');
            });
        });
    }
}
