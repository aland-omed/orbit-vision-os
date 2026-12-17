<?php

declare(strict_types=1);

namespace App\Modules\Creative\Domain;

use RuntimeException;

/** A design spec or render request Laravel refuses; `errorCode` and `status` are the HTTP answer. */
final class DesignSpecRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
