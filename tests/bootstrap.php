<?php

declare(strict_types=1);

// Acquired before application boot or destructive test-schema preparation.
$orbitTestLock = fopen(sys_get_temp_dir().'/orbit-postgres-55432-orbit_testing.lock', 'c');
if ($orbitTestLock === false || ! flock($orbitTestLock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Orbit tests are already using orbit_testing. Wait for that suite to finish.\n");
    exit(75);
}
// Keep the descriptor alive through the whole process; kernel releases it on crash.
$GLOBALS['orbit_test_database_lock'] = $orbitTestLock;
require dirname(__DIR__).'/vendor/autoload.php';
