<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use RuntimeException;

/** A consultation Laravel refuses; `errorCode` and `status` are the HTTP answer. */
final class ConsultationRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
