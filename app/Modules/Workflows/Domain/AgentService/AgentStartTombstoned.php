<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain\AgentService;

use RuntimeException;

/**
 * 409 `not_started`: an interrupt tombstoned this start before it reached the agent service, so it
 * never ran and never will (re-review M2). Conclusive on any call of the start.
 */
final class AgentStartTombstoned extends RuntimeException {}
