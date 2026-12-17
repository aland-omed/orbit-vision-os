<?php

declare(strict_types=1);

namespace App\Modules\Creative\Domain;

use RuntimeException;

/** An image tool call Laravel refuses; `errorCode` and `status` are the HTTP answer, `details` are safe to show the model. */
final class ImageRefused extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
