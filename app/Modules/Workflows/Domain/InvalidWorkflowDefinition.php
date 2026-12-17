<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use InvalidArgumentException;

/** A workflow definition file that breaks the rules in docs/WORKFLOWS.md. */
final class InvalidWorkflowDefinition extends InvalidArgumentException
{
    public static function because(string $key, string $reason): self
    {
        return new self("Workflow definition {$key}: {$reason}");
    }
}
