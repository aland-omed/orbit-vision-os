<?php

declare(strict_types=1);

namespace App\Modules\Testing\Domain;

use RuntimeException;

/** An office test action the engine's state does not allow; answered as `{ok: false, error}`. */
final class OfficeTestRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }

    public static function notFound(string $what): self
    {
        return new self('not_found', "{$what} not found.", 404);
    }
}
