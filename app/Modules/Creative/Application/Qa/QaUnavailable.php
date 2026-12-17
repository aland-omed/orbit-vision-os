<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application\Qa;

use RuntimeException;

/** QA could not measure something (render service down, stored file missing). Not a failed check: it uses no revision round. */
final class QaUnavailable extends RuntimeException {}
