<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Domain;

use RuntimeException;

/** The platform refused the post (4xx, limits, policy). Never retried. */
final class PlatformRejected extends RuntimeException {}
