<?php

declare(strict_types=1);

namespace App\Modules\Testing;

use App\Modules\Testing\Console\PerfExplainCommand;
use App\Modules\Testing\Console\PerfQueueCommand;
use App\Modules\Testing\Console\PerfSeedCommand;
use App\Modules\Testing\Console\PerfTokenCommand;
use App\Modules\Testing\Http\OfficeTestController;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Local-only test endpoints (docs/API-CONTRACTS.md A.1). The routes exist only in the `local` and
 * `testing` environments with `orbit.testing_endpoints` on; anywhere else they are not registered.
 */
final class TestingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PerfSeedCommand::class, PerfTokenCommand::class, PerfQueueCommand::class, PerfExplainCommand::class]);
        }
        self::registerRoutes($this->app);
    }

    public static function enabled(Application $app): bool
    {
        return $app->environment(['local', 'testing']) && config('orbit.testing_endpoints') === true;
    }

    public static function registerRoutes(Application $app): void
    {
        if (! self::enabled($app)) {
            return;
        }
        Route::middleware(['web', 'auth', 'scope.user'])->prefix('api/v1/testing')->group(function (): void {
            Route::post('office', OfficeTestController::class);
        });
    }
}
