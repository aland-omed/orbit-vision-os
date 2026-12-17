<?php

declare(strict_types=1);

namespace App\Modules\Artifacts\Domain;

use RuntimeException;

/** An artifact tool call Laravel refuses; `errorCode` and `status` are the HTTP answer. */
final class ArtifactRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
