<?php

declare(strict_types=1);

namespace App\Modules\Director\Domain;

use InvalidArgumentException;

/** The agent service took the turn; `sessionId` is stored in `director_sessions` only. */
final readonly class DirectorTurnAccepted
{
    public const SESSION_PATTERN = '/^[A-Za-z0-9._:-]{1,128}$/';

    public function __construct(public string $sessionId, public ?string $model)
    {
        if (preg_match(self::SESSION_PATTERN, $sessionId) !== 1) {
            throw new InvalidArgumentException('Invalid Director session id.');
        }
    }
}
