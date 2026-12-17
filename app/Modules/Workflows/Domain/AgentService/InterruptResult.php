<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain\AgentService;

/** What the agent service knew about a step when asked to interrupt it. */
enum InterruptResult: string
{
    /** A start was recorded for the step (the session was aborted or had already finished). */
    case Aborted = 'aborted';

    /** That start was never recorded and is now tombstoned: it never ran and never will (404). */
    case NotFound = 'not_found';
}
