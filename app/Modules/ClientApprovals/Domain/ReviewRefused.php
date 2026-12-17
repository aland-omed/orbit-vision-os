<?php

declare(strict_types=1);

namespace App\Modules\ClientApprovals\Domain;

use RuntimeException;

/** A review-pack rule said no. */
final class ReviewRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
