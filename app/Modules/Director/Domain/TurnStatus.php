<?php

declare(strict_types=1);

namespace App\Modules\Director\Domain;

/** `director_turns.status` (docs/API-CONTRACTS.md section A, `POST /director/turns`). */
enum TurnStatus: string
{
    /** Row written, the agent service call not answered yet. */
    case Starting = 'starting';
    case Running = 'running';
    case Completed = 'completed';
    case Interrupted = 'interrupted';
    case Failed = 'failed';
    /** No Anthropic key: nothing was sent, a labelled system card says so (rule 8). */
    case TestMode = 'test_mode';
    /** The agent service could not be reached; nothing was sent. */
    case Unavailable = 'unavailable';

    public function isOpen(): bool
    {
        return $this === self::Starting || $this === self::Running;
    }

    /** @return list<string> */
    public static function open(): array
    {
        return [self::Starting->value, self::Running->value];
    }
}
