<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use RuntimeException;
use Throwable;

/** The render service could not be reached, or refused a request; `errorCode` is its error code or `render_unavailable`. */
final class RenderServiceError extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
