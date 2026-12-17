<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Domain;

/** A platform success: the id the platform gave the post. */
final readonly class PublishOutcome
{
    public function __construct(public string $externalPostId) {}
}
