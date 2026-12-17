<?php

declare(strict_types=1);

namespace App\Modules\Research\Domain;

use RuntimeException;

/** A fetch record Laravel will not write; `errorCode` and `status` are the HTTP answer. */
final class FetchRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
