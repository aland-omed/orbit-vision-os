<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain\AgentService;

use RuntimeException;

/** The agent service did not give a usable answer; whether a session exists is unknown. */
final class AgentServiceUnavailable extends RuntimeException {}
