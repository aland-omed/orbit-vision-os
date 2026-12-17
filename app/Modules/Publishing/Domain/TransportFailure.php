<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Domain;

use RuntimeException;

/** A failure worth retrying: the network, a 429 or a 5xx. The only error class that is retried. */
final class TransportFailure extends RuntimeException {}
