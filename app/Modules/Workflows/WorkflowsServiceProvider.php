<?php

declare(strict_types=1);

namespace App\Modules\Workflows;

use App\Modules\Workflows\Console\LoadWorkflowDefinitionsCommand;
use App\Modules\Workflows\Console\RecoverCommand;
use App\Modules\Workflows\Domain\AgentService\AgentService;
use App\Modules\Workflows\Http\InternalConsultationController;
use App\Modules\Workflows\Http\InternalContextController;
use App\Modules\Workflows\Http\InternalRunController;
use App\Modules\Workflows\Http\InternalStepController;
use App\Modules\Workflows\Http\RolePanelController;
use App\Modules\Workflows\Http\RunControlController;
use App\Modules\Workflows\Http\RunHistoryController;
use App\Modules\Workflows\Infrastructure\HttpAgentService;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class WorkflowsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(WorkflowDefinitions::class);
        $this->app->bind(AgentService::class, fn (): HttpAgentService => new HttpAgentService(
            baseUrl: (string) config('orbit.agent_service_url'),
            serviceToken: (string) config('orbit.service_token'),
            timeoutSeconds: (int) config('orbit.agent_service_timeout_seconds'),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([RecoverCommand::class, LoadWorkflowDefinitionsCommand::class]);
        }

        // The agent panel (p1.agent_panel): session auth, CSRF through `web`, the user's RLS scope.
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::get('roles/{key}', [RolePanelController::class, 'show'])->where('key', '[a-z][a-z0-9_]{0,63}');
            // 10 asks per minute per user: each one can start paid AI work (review L10).
            Route::post('roles/{key}/ask', [RolePanelController::class, 'ask'])->where('key', '[a-z][a-z0-9_]{0,63}')->middleware('throttle:10,1');
            Route::get('runs', [RunHistoryController::class, 'index']);
            Route::get('runs/{run}', [RunHistoryController::class, 'show'])->whereUuid('run');
            Route::post('runs/{run}/stop', [RunControlController::class, 'stop'])->whereUuid('run');
        });

        Route::middleware(['api', 'capability:graph:read'])->prefix('internal/v1')->group(function (): void {
            Route::get('runs', [InternalRunController::class, 'index']);
            Route::get('runs/{run}', [InternalRunController::class, 'show'])->whereUuid('run');
        });

        // consult_ask (p2.engine_full): a step asks another role one question and reads the answer.
        Route::middleware(['api', 'capability:consult:ask'])->prefix('internal/v1')->group(function (): void {
            Route::post('consultations', [InternalConsultationController::class, 'store']);
            Route::get('consultations/{consultation}', [InternalConsultationController::class, 'show'])->whereUuid('consultation');
        });

        // Lifecycle and context: any role's step token (every role holds context:read), for its
        // own step only.
        Route::middleware(['api', 'capability:context:read'])->prefix('internal/v1')->group(function (): void {
            Route::post('steps/{step}/heartbeat', [InternalStepController::class, 'heartbeat'])->whereUuid('step');
            Route::get('context/{pack}', [InternalContextController::class, 'show'])->whereUuid('pack');
        });

        // Completion is the agent runtime's report, not a tool call: service token, so an attempt
        // whose capability token was revoked (cancelled, interrupted) can still report its spend.
        // The stored session id binds the call to the step.
        Route::middleware(['api', 'service'])->prefix('internal/v1')->group(function (): void {
            Route::post('steps/{step}/complete', [InternalStepController::class, 'complete'])->whereUuid('step');
            Route::post('steps/{step}/fail', [InternalStepController::class, 'fail'])->whereUuid('step');
        });
    }
}
