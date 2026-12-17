<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Domain;

use RuntimeException;

/** The emergency stop became active between the gate and an adapter's final call; nothing was made public. */
final class PublishHeld extends RuntimeException {}
