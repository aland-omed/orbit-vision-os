<?php

declare(strict_types=1);

namespace App\Modules\Director\Infrastructure;

use App\Modules\Director\Domain\DirectorBroadcaster;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Broadcasts Director deltas through the app's broadcaster (Reverb). A failed broadcast is logged
 * and dropped: the turn row holds the same text and cards, and the chat rebuilds from
 * `GET /api/v1/director/turns`.
 */
final class ReverbDirectorBroadcaster implements DirectorBroadcaster
{
    public function send(string $userId, array $delta): void
    {
        try {
            broadcast(new DirectorDeltaBroadcast($userId, $delta));
        } catch (Throwable $e) {
            Log::warning('director delta broadcast failed', ['user_id' => $userId, 'turn_id' => $delta['turn_id'] ?? null, 'error' => $e::class]);
        }
    }
}
