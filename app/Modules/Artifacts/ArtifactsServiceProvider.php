<?php

declare(strict_types=1);

namespace App\Modules\Artifacts;

use App\Modules\Artifacts\Http\InternalArtifactController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Artifacts v0 (p1.roles_v0): written by role steps, status set by their approval gate. */
final class ArtifactsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'capability:artifact:write'])->prefix('internal/v1')->group(function (): void {
            Route::post('artifacts', [InternalArtifactController::class, 'store']);
        });
        Route::middleware(['api', 'capability:artifact:read'])->prefix('internal/v1')->group(function (): void {
            Route::get('artifacts', [InternalArtifactController::class, 'index']);
            Route::get('artifacts/{artifact}', [InternalArtifactController::class, 'show'])->whereUuid('artifact');
        });
        Route::middleware(['api', 'capability:approval:request'])->prefix('internal/v1')->group(function (): void {
            Route::post('artifacts/{artifact}/submit', [InternalArtifactController::class, 'submit']);
        });
    }
}
