<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Application\LoadOccasions;
use App\Modules\Roles\Application\LoadRolePrompts;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Local development seed: the workflow definitions, the runtime roles with their prompt versions,
 * the occasion registry (only human-verified entries; database/occasions/registry.php) and one
 * owner account. The owner password comes from ORBIT_SEED_OWNER_PASSWORD; without it, a generated
 * password is written to storage/app/private/seed-owner-password.txt (gitignored) only in the
 * local environment against the dev database. In testing a fixed password is used and no file is
 * written; anywhere else the seeder refuses rather than overwrite the dev owner's file.
 */
final class DatabaseSeeder extends Seeder
{
    /** Where a generated dev owner password is written (local development only), under storage/. */
    public const PASSWORD_FILE = 'app/private/seed-owner-password.txt';

    /** A fixed password for seeded test databases; never written anywhere. */
    public const TESTING_PASSWORD = 'orbit-testing-owner-password';

    /** The local development database (docker/compose.yml); tests use orbit_testing. */
    public const DEV_DATABASE = 'orbit';

    public function run(DatabaseScope $scope, LoadWorkflowDefinitions $workflows, LoadRolePrompts $roles, LoadOccasions $occasions): void
    {
        $loaded = $scope->runAsOwner(fn (): array => $workflows->handleAll());
        $this->command?->info('Workflow definitions: '.json_encode($loaded, JSON_THROW_ON_ERROR));
        $prompts = $scope->runAsOwner(fn (): array => $roles->handle());
        $this->command?->info('Role prompts: '.json_encode($prompts, JSON_THROW_ON_ERROR));
        $registry = $scope->runAsOwner(fn (): array => $occasions->handle());
        $this->command?->info('Occasion registry: '.json_encode($registry, JSON_THROW_ON_ERROR));

        $scope->runAsOwner(function (): void {
            if (User::query()->where('email', 'owner@orbit.test')->exists()) {
                $this->command?->info('owner@orbit.test already exists; password unchanged.');

                return;
            }

            User::query()->create([
                'name' => 'Orbit Owner',
                'email' => 'owner@orbit.test',
                'password' => $this->ownerPassword(),
                'locale' => 'en',
                'role_rbac' => Role::Owner,
            ]);
        });
    }

    private function ownerPassword(): string
    {
        $password = config('orbit.seed_owner_password');
        if (is_string($password) && $password !== '') {
            return $password;
        }
        if (app()->environment('testing')) {
            return self::TESTING_PASSWORD;
        }
        $database = (string) DB::connection()->getDatabaseName();
        if (! app()->environment('local') || $database !== self::DEV_DATABASE) {
            throw new RuntimeException("Set ORBIT_SEED_OWNER_PASSWORD to seed {$database}: a generated password is written only for the local dev database (".self::DEV_DATABASE.').');
        }
        $password = Str::password(20);
        $path = storage_path(self::PASSWORD_FILE);
        @mkdir(dirname($path), 0700, true);
        file_put_contents($path, $password.PHP_EOL);
        chmod($path, 0600);
        $this->command?->info("Generated owner password written to {$path}");

        return $password;
    }
}
