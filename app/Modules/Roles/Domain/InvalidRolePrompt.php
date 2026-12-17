<?php

declare(strict_types=1);

namespace App\Modules\Roles\Domain;

use RuntimeException;

/** A role catalog entry or role prompt file that breaks the rules in docs/AGENTS.md. */
final class InvalidRolePrompt extends RuntimeException
{
    public static function because(string $subject, string $reason): self
    {
        return new self("Role prompt {$subject}: {$reason}");
    }
}
