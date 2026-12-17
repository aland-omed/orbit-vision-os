<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use RuntimeException;

/** `POST /runs/{id}/stop` refused: `not_found` (not visible to the caller) or `run_terminal`. */
final class RunNotStoppable extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
