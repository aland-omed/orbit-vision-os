<?php

declare(strict_types=1);

namespace App\Modules\ClientApprovals;

use App\Modules\ClientApprovals\Http\ReviewPackController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Review packs and the client viewer's approval screens (Phase 4). */
final class ClientApprovalsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::get('clients/{client}/review-packs', [ReviewPackController::class, 'index'])->whereUuid('client');
            Route::post('clients/{client}/review-packs', [ReviewPackController::class, 'build'])->whereUuid('client');
            Route::post('clients/{client}/review-packs/{pack}/send', [ReviewPackController::class, 'send'])->whereUuid(['client', 'pack']);
            Route::get('portal/review-packs', [ReviewPackController::class, 'portal']);
            Route::post('portal/review-pack-items/{item}/decision', [ReviewPackController::class, 'decide'])->whereUuid('item');
        });
    }
}
