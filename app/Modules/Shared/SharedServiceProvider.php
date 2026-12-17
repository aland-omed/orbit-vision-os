<?php

declare(strict_types=1);

namespace App\Modules\Shared;

use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Throwable;

final class SharedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(DatabaseScope::class, fn (): DatabaseScope => new DatabaseScope(DB::connection()));
    }

    public function boot(): void
    {
        // Postgres reverts set_config on rollback (including savepoints); restore the PHP state.
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            if ($event->connectionName !== DB::getDefaultConnection() || ! $this->app->resolved(DatabaseScope::class)) {
                return;
            }
            try {
                $this->app->make(DatabaseScope::class)->reapply();
            } catch (Throwable $e) {
                // Do not mask the exception that caused the rollback; a dead connection has no scope.
                Log::error('database scope reapply after rollback failed', ['exception' => $e::class, 'code' => (string) $e->getCode()]);
            }
        });

        // Workers reuse one connection, so each queued job starts and ends with no scope. A sync
        // job runs inside the dispatching request and keeps that request's scope.
        $reset = function (JobProcessing|JobProcessed|JobFailed $event): void {
            if (config("queue.connections.{$event->connectionName}.driver") !== 'sync') {
                $this->app->make(DatabaseScope::class)->reset();
            }
        };
        Event::listen(JobProcessing::class, $reset);
        Event::listen(JobProcessed::class, $reset);
        Event::listen(JobFailed::class, $reset);
    }
}
