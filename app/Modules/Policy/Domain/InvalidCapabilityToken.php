<?php

declare(strict_types=1);

namespace App\Modules\Policy\Domain;

use RuntimeException;

final class InvalidCapabilityToken extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
