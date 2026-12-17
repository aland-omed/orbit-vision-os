<?php

declare(strict_types=1);

namespace App\Modules\Radar;

use App\Modules\Radar\Domain\NewsFeed;
use App\Modules\Radar\Http\OpportunityController;
use App\Modules\Radar\Http\ResearchTaskController;
use App\Modules\Radar\Infrastructure\HttpNewsFeed;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** W10 weekly radar: opportunities, human research capture, Monday digest (p7.radar). */
final class RadarServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(NewsFeed::class, HttpNewsFeed::class);
    }

    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::get('clients/{client}/opportunities', [OpportunityController::class, 'index'])->whereUuid('client');
            Route::post('clients/{client}/opportunities/{id}/decision', [OpportunityController::class, 'decide'])->whereUuid(['client', 'id']);
            Route::get('clients/{client}/radar/digest', [OpportunityController::class, 'digest'])->whereUuid('client');
            Route::get('research-tasks', [ResearchTaskController::class, 'index']);
            Route::post('research-tasks', [ResearchTaskController::class, 'store']);
            Route::post('research-tasks/{id}/capture', [ResearchTaskController::class, 'capture'])->whereUuid('id');
            Route::post('research-tasks/{id}/evidence', [ResearchTaskController::class, 'evidence'])->whereUuid('id');
            Route::post('research-tasks/{id}/close', [ResearchTaskController::class, 'close'])->whereUuid('id');
        });
    }
}
