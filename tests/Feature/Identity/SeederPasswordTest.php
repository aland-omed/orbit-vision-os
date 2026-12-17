<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;

/*
 * The seeder must never write the dev owner's password file outside local development against the
 * dev database (regression: a seeder run in a test rewrote storage/app/private/seed-owner-password.txt).
 */

it('never touches the dev password file when seeding in testing', function (): void {
    config(['orbit.seed_owner_password' => null]);
    $real = storage_path(DatabaseSeeder::PASSWORD_FILE);
    $before = is_file($real) ? [filemtime($real), hash_file('sha256', $real)] : null;

    // A temp storage path as well: nothing is created there either.
    $original = app()->storagePath();
    $temp = sys_get_temp_dir().'/orbit-seed-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($temp);
    app()->useStoragePath($temp);
    try {
        $this->seed(DatabaseSeeder::class);
    } finally {
        app()->useStoragePath($original);
    }

    clearstatcache();
    expect(is_file("{$temp}/".DatabaseSeeder::PASSWORD_FILE))->toBeFalse()
        ->and(is_file($real) ? [filemtime($real), hash_file('sha256', $real)] : null)->toBe($before);
    $owner = asOwner(fn () => User::query()->where('email', 'owner@orbit.test')->sole());
    expect(Hash::check(DatabaseSeeder::TESTING_PASSWORD, $owner->password))->toBeTrue();
});

it('uses ORBIT_SEED_OWNER_PASSWORD when it is set', function (): void {
    config(['orbit.seed_owner_password' => 'configured-password-123']);
    $this->seed(DatabaseSeeder::class);
    $owner = asOwner(fn () => User::query()->where('email', 'owner@orbit.test')->sole());
    expect(Hash::check('configured-password-123', $owner->password))->toBeTrue();
});
