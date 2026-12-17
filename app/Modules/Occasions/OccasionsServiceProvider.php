<?php

declare(strict_types=1);

namespace App\Modules\Occasions;

use App\Modules\Occasions\Http\OccasionController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The occasion registry UI backend: resolved dates, human verification, announcements (p7.occasions). */
final class OccasionsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::get('occasions', [OccasionController::class, 'index']);
            Route::get('occasions/verification-tasks', [OccasionController::class, 'tasks']);
            Route::post('occasions', [OccasionController::class, 'store']);
            Route::post('occasions/{id}/verify', [OccasionController::class, 'verify'])->whereUuid('id');
            Route::post('occasions/{id}/announcements', [OccasionController::class, 'announce'])->whereUuid('id');
        });
    }
}
