<?php

declare(strict_types=1);

namespace App\Modules\Shared\Domain;

use RuntimeException;

/** A refusal with a stable error code; the API layer turns it into a 4xx answer (`ClientWrites`). */
final class Refusal extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
