<?php

declare(strict_types=1);

namespace App\Modules\Publishing;

use App\Modules\Approvals\Http\ExternalApprovalController;
use App\Modules\Publishing\Application\PublicationDecision;
use App\Modules\Publishing\Console\PublishDueCommand;
use App\Modules\Publishing\Http\InternalPublishController;
use App\Modules\Publishing\Http\PolicyController;
use App\Modules\Publishing\Http\PublicationController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class PublishingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PublicationDecision::class], 'external_approval_effects');
    }

    public function boot(): void
    {
        $this->commands([PublishDueCommand::class]);
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::post('approvals/external/{approval}', [ExternalApprovalController::class, 'decide'])->whereUuid('approval');
            Route::post('policies/{policy}/deactivate', [PolicyController::class, 'deactivate'])->whereUuid('policy');
            Route::prefix('clients/{client}')->whereUuid('client')->group(function (): void {
                Route::get('publications', [PublicationController::class, 'index']);
                Route::post('publications', [PublicationController::class, 'store']);
                Route::post('policies', [PolicyController::class, 'store']);
            });
        });
        Route::middleware(['api', 'capability:publish:schedule'])->prefix('internal/v1')->group(function (): void {
            Route::post('publications/schedule', [InternalPublishController::class, 'schedule']);
        });
    }
}
