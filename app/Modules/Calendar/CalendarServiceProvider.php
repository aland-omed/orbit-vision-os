<?php

declare(strict_types=1);

namespace App\Modules\Calendar;

use App\Modules\Calendar\Http\CalendarController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class CalendarServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/clients/{client}')->whereUuid('client')->group(function (): void {
            Route::get('calendar', [CalendarController::class, 'show']);
            Route::post('work-items', [CalendarController::class, 'store']);
            Route::post('work-items/{item}/schedule', [CalendarController::class, 'reschedule'])->whereUuid('item');
        });
    }
}
