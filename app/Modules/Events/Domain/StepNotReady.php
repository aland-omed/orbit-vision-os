<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

use RuntimeException;

/** A valid agent event that arrived before Laravel recorded its step's session: retried, not dead-lettered. */
final class StepNotReady extends RuntimeException {}
