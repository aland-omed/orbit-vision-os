<?php

declare(strict_types=1);

namespace App\Modules\Production\Domain;

use RuntimeException;

/** A production rule other than capacity said no (wrong stage, role, brief, duplicate, order). */
final class AssignmentRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
