<?php

declare(strict_types=1);

namespace App\Modules\Director\Domain;

/**
 * Sends one `director.delta` message on the private channel `director.{user_id}`
 * (docs/PROTOCOLS.md section 10). The Reverb adapter is ReverbDirectorBroadcaster; tests bind a fake.
 */
interface DirectorBroadcaster
{
    /** @param array<string, mixed> $delta */
    public function send(string $userId, array $delta): void;
}
