<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use RuntimeException;

/** "Ask this role" cannot start: see the reason code. */
final class AskUnavailable extends RuntimeException
{
    public function __construct(public readonly AskUnavailableReason $reason, string $message)
    {
        parent::__construct($message);
    }
}
