<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

/** Why "Ask this role" is not available: a fixed list the frontend localizes (docs/API-CONTRACTS.md). */
enum AskUnavailableReason: string
{
    /** The Director is asked in its long-lived Director session, never a step session. */
    case DirectorSession = 'director_session';

    /** Template Studio runs Codex template tasks and answers no questions. */
    case CodexRole = 'codex_role';

    /** No active `ask_{role}` version is loaded. */
    case DefinitionInactive = 'definition_inactive';

    /** The active version is not one read-only step of this role. */
    case DefinitionInvalid = 'definition_invalid';
}
