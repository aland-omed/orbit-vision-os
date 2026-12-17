<?php

declare(strict_types=1);

namespace App\Modules\Director;

use App\Modules\Director\Console\ConsumeDirectorDeltasCommand;
use App\Modules\Director\Domain\DirectorAgent;
use App\Modules\Director\Domain\DirectorBroadcaster;
use App\Modules\Director\Http\DirectorController;
use App\Modules\Director\Http\InternalDirectorToolController;
use App\Modules\Director\Infrastructure\HttpDirectorAgent;
use App\Modules\Director\Infrastructure\ReverbDirectorBroadcaster;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class DirectorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DirectorAgent::class, fn (): HttpDirectorAgent => new HttpDirectorAgent(
            baseUrl: (string) config('orbit.agent_service_url'),
            serviceToken: (string) config('orbit.service_token'),
            timeoutSeconds: (int) config('orbit.agent_service_timeout_seconds'),
        ));
        $this->app->bind(DirectorBroadcaster::class, ReverbDirectorBroadcaster::class);
    }

    public function boot(): void
    {
        // Director write tools: 30 calls per minute per turn token (security review L4).
        RateLimiter::for('director-tools', function (Request $request): Limit {
            $claims = $request->attributes->get(AuthenticateCapabilityToken::ATTRIBUTE);

            return Limit::perMinute(30)->by($claims instanceof CapabilityClaims ? 'director-tools:'.$claims->jti : 'director-tools:'.$request->ip());
        });

        if ($this->app->runningInConsole()) {
            $this->commands([ConsumeDirectorDeltasCommand::class]);
        }

        // The Director chat: session auth, CSRF through `web`, the user's scope (RLS, app.user_id).
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/director')->group(function (): void {
            Route::post('turns', [DirectorController::class, 'start'])->middleware('throttle:20,1');
            Route::get('turns', [DirectorController::class, 'index']);
            Route::post('interrupt', [DirectorController::class, 'interrupt']);
        });

        // Director tools (docs/API-CONTRACTS.md section B, ADR 0013). Scope per route.
        Route::middleware(['api', 'capability:graph:read'])->prefix('internal/v1')->group(function (): void {
            Route::get('roles', [InternalDirectorToolController::class, 'roles']);
            Route::get('steps', [InternalDirectorToolController::class, 'steps']);
        });
        // `knowledge_search` lives in the Knowledge module (p1.roles_v0), same route.
        Route::middleware(['api', 'capability:run:create'])->prefix('internal/v1')->group(function (): void {
            Route::post('runs', [InternalDirectorToolController::class, 'createRun'])->middleware('throttle:director-tools');
        });
        Route::middleware(['api', 'capability:run:stop'])->prefix('internal/v1')->group(function (): void {
            Route::post('runs/{run}/stop', [InternalDirectorToolController::class, 'stopRun'])->whereUuid('run')->middleware('throttle:director-tools');
        });
        Route::middleware(['api', 'capability:approval:request'])->prefix('internal/v1')->group(function (): void {
            Route::post('approvals/request', [InternalDirectorToolController::class, 'requestApproval'])->middleware('throttle:director-tools');
        });
        Route::middleware(['api', 'capability:ops:read'])->prefix('internal/v1')->group(function (): void {
            Route::get('alerts', [InternalDirectorToolController::class, 'alerts']);
        });
    }
}
