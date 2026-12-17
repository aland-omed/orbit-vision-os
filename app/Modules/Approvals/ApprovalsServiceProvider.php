<?php

declare(strict_types=1);

namespace App\Modules\Approvals;

use App\Modules\Approvals\Http\ApprovalController;
use App\Modules\Approvals\Http\InternalApprovalController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class ApprovalsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The owner's decision (p1.approval): session auth, CSRF through `web`, the user's RLS scope.
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::post('approvals', [ApprovalController::class, 'decide'])->middleware('throttle:60,1');
        });

        Route::middleware(['api', 'capability:graph:read'])->prefix('internal/v1')->group(function (): void {
            Route::get('approvals', [InternalApprovalController::class, 'index']);
        });
    }
}
