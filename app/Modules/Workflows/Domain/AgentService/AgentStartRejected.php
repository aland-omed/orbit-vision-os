<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain\AgentService;

use RuntimeException;

/** The agent service refused the start request (4xx other than test mode); nothing started. */
final class AgentStartRejected extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode)
    {
        parent::__construct("Agent service refused the step start ({$status} {$errorCode}).");
    }
}
