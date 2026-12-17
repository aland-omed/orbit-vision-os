<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Domain;

use RuntimeException;

/** A proposal, onboarding start or bulk decision the platform refuses, with the API error code. */
final class ProposalRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
