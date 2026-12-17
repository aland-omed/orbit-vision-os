<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Feature tests. Migrations run as the schema owner; tests then run as the runtime role
 * orbit_app, exactly like the application, so grants and row-level security are exercised for
 * real. The override lives here because a trait method would win over a parent class method.
 */
abstract class DatabaseTestCase extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private refreshOrbitDatabase;
    }

    /**
     * Refuse destructive test setup against anything except the disposable test databases:
     * `orbit_testing`, or one of the isolated copies `orbit_testing_a`..`_f` used by parallel agents.
     */
    public function refreshDatabase(): void
    {
        foreach (['pgsql', 'pgsql_migrator'] as $connection) {
            if (preg_match('/\Aorbit_testing(_[a-f])?\z/', (string) config("database.connections.{$connection}.database")) !== 1
                || (config("database.connections.{$connection}.url") ?? '') !== '') {
                throw new \RuntimeException('Orbit tests may reset only orbit_testing (or orbit_testing_a..f) with no connection URL override.');
            }
        }
        $this->refreshOrbitDatabase();
    }

    /** @return array<string, mixed> */
    protected function migrateFreshUsing()
    {
        return ['--database' => 'pgsql_migrator', '--drop-views' => $this->shouldDropViews(), '--drop-types' => $this->shouldDropTypes(), '--seed' => false];
    }
}
