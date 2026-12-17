<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Domain;

use RuntimeException;

/** A decision that cannot be recorded: the API error code and HTTP status travel with it. */
final class ApprovalRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
