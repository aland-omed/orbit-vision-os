<?php

declare(strict_types=1);

namespace App\Modules\Creative\Domain;

use RuntimeException;

/** A template task request or decision refused with an API error code (docs/API-CONTRACTS.md E.2). */
final class TemplateTaskRefused extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(public readonly string $errorCode, public readonly int $httpStatus, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
