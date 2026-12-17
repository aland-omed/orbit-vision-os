<?php

declare(strict_types=1);

namespace App\Modules\Costs\Domain;

use RuntimeException;

/** An idempotency key that was already recorded for a different operation or amount. */
final class IdempotencyConflict extends RuntimeException {}
