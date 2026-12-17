<?php

declare(strict_types=1);

namespace App\Modules\Research;

use App\Modules\Research\Http\InternalResearchCacheController;
use App\Modules\Research\Http\InternalResearchController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** `web_search` (test mode) and recorded `web_fetch` sources (p1.roles_v0). */
final class ResearchServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'capability:web:read'])->prefix('internal/v1')->group(function (): void {
            Route::post('research/search', [InternalResearchController::class, 'search']);
            Route::post('research/fetch', [InternalResearchController::class, 'fetch']);
            Route::post('research/cache/lookup', [InternalResearchCacheController::class, 'lookup']);
            Route::post('research/cache/store', [InternalResearchCacheController::class, 'store']);
        });
    }
}
