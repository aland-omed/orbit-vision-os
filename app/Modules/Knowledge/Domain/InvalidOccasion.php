<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Domain;

use RuntimeException;

/** A registry entry without its source, check or verifier, or with a malformed date rule. */
final class InvalidOccasion extends RuntimeException
{
    public static function because(string $subject, string $reason): self
    {
        return new self("Occasion {$subject}: {$reason}");
    }
}
