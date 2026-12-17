<?php

declare(strict_types=1);

namespace App\Modules\Shared\Domain;

use RuntimeException;

/** A request the domain refuses with a stable error code and HTTP status (Phase 7 owner API). */
final class RequestRefused extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
