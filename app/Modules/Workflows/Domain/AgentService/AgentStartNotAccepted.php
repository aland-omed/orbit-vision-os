<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain\AgentService;

use RuntimeException;

/**
 * The agent service said it did not start the step (503 `busy`, 429, 408) or could not be reached
 * at all (connection refused). Conclusive only for the first call of a start: a later call does not
 * prove that an earlier ambiguous one started nothing.
 */
final class AgentStartNotAccepted extends RuntimeException {}
