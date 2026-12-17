<?php

declare(strict_types=1);

namespace App\Modules\Director\Domain;

use RuntimeException;

/** A Director request that cannot be served; the API error code and HTTP status travel with it. */
final class TurnRefused extends RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
