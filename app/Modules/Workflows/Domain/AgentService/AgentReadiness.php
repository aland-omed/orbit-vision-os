<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain\AgentService;

/** What the dispatcher may do with the agent service right now. */
enum AgentReadiness: string
{
    /** Reachable and holding an Anthropic key: steps start for real. */
    case Live = 'live';

    /** Reachable without an Anthropic key: labeled test mode, nothing may report success (rule 8). */
    case TestMode = 'test_mode';

    /** Not reachable: nothing starts, steps stay queued. */
    case Unreachable = 'unreachable';
}
