<?php

declare(strict_types=1);

namespace App\Modules\Evals;

use App\Modules\Evals\Http\EvalController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Evaluation harness: dataset from decided work, scored runs per prompt version, reliability (p7.evals). */
final class EvalsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/evals')->group(function (): void {
            Route::get('dataset', [EvalController::class, 'dataset']);
            Route::post('dataset/build', [EvalController::class, 'build']);
            Route::get('runs', [EvalController::class, 'runs']);
            Route::post('runs', [EvalController::class, 'start']);
            Route::get('compare', [EvalController::class, 'compare']);
            Route::get('reliability', [EvalController::class, 'reliability']);
        });
    }
}
