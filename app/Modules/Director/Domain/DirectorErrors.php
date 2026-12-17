<?php

declare(strict_types=1);

namespace App\Modules\Director\Domain;

/**
 * Laravel-owned wording for the agent's Director error codes (security review L11). The agent's own
 * message is never stored or broadcast; an unknown code becomes `turn_failed`.
 */
final class DirectorErrors
{
    private const MESSAGES = [
        'max_turns' => 'The Director used all its turns for this message without finishing.',
        'max_budget' => 'The Director reached its budget for this message before finishing.',
        'deadline' => 'The Director ran past its time limit for this message.',
        'interrupted' => 'The Director was stopped before it finished.',
        'execution_error' => 'The Director session failed with an error.',
        'tools_unavailable' => 'The tools the Director needs were not available.',
        'session_busy' => 'The Director was still busy with another message.',
        'turn_failed' => 'The Director could not answer this message.',
    ];

    /** @return array{code: string, message: string} */
    public static function for(string $agentCode): array
    {
        $code = array_key_exists($agentCode, self::MESSAGES) ? $agentCode : 'turn_failed';

        return ['code' => $code, 'message' => self::MESSAGES[$code]];
    }
}
