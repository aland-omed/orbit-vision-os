<?php

declare(strict_types=1);

namespace App\Modules\Policy;

use App\Modules\Policy\Http\AuthenticateCapabilityOrServiceToken;
use App\Modules\Policy\Http\ExecutionController;
use App\Modules\Policy\Http\PolicyController;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Throwable;

final class PolicyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The agent's policy gate reads this before every tool call (docs/API-CONTRACTS.md C.1).
        // A step's token, or the service token alone for the readiness probe (agency-level answer).
        Route::middleware(['api', AuthenticateCapabilityOrServiceToken::class.':context:read'])->prefix('internal/v1')->group(function (): void {
            Route::get('policy/state', [PolicyController::class, 'state']);
        });

        // Per-client pause for the owner (`control-ai`), CSRF through `web`, the user's RLS scope.
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1')->group(function (): void {
            Route::get('execution', ExecutionController::class);
            Route::post('clients/{client}/pause', [PolicyController::class, 'pause'])->whereUuid('client');
            Route::post('clients/{client}/resume', [PolicyController::class, 'resume'])->whereUuid('client');
        });

        // The agent service refuses to start until this answers (docs/GETTING-STARTED.md).
        Route::middleware(['api', 'service'])->prefix('internal/v1')->group(function (): void {
            Route::get('health', function () {
                $check = static function (callable $probe): bool {
                    try {
                        $probe();

                        return true;
                    } catch (Throwable) {
                        return false;
                    }
                };
                $database = $check(fn () => DB::select('select 1'));
                $redis = $check(fn () => Redis::connection()->ping());

                return ApiResponse::ok(['app' => 'orbit-vision-os', 'database' => $database, 'redis' => $redis], $database && $redis ? 200 : 503);
            });
        });
    }
}
