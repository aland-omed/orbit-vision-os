<?php

declare(strict_types=1);

namespace App\Modules\Lessons;

use App\Modules\Lessons\Http\LessonCandidateController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** W13 lessons loop: candidates with evidence, the owner's decision, feedback patterns (p7.lessons). */
final class LessonsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/clients/{client}')->whereUuid('client')->group(function (): void {
            Route::get('lesson-candidates', [LessonCandidateController::class, 'index']);
            Route::post('lesson-candidates/generate', [LessonCandidateController::class, 'generate']);
            Route::post('lesson-candidates/{id}/accept', [LessonCandidateController::class, 'accept'])->whereUuid('id');
            Route::post('lesson-candidates/{id}/reject', [LessonCandidateController::class, 'reject'])->whereUuid('id');
            Route::get('feedback/patterns', [LessonCandidateController::class, 'patterns']);
        });
    }
}
