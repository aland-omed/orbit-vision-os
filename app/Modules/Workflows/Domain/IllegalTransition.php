<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use LogicException;

/** A status change the state machine in docs/PROTOCOLS.md section 9 does not allow. */
final class IllegalTransition extends LogicException
{
    public static function step(string $from, string $to): self
    {
        return new self("Step cannot move from {$from} to {$to}.");
    }

    public static function run(string $from, string $to): self
    {
        return new self("Run cannot move from {$from} to {$to}.");
    }
}
