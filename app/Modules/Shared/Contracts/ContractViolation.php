<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use InvalidArgumentException;

/** A boundary payload that does not match docs/API-CONTRACTS.md. */
final class ContractViolation extends InvalidArgumentException
{
    public static function field(string $contract, string $field, string $expected): self
    {
        return new self("{$contract}: {$field} must be {$expected}");
    }
}
