<?php

declare(strict_types=1);

namespace App\Modules\Director\Infrastructure;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/** One `director.delta` on `private-director.{user_id}` (docs/PROTOCOLS.md section 10). */
final readonly class DirectorDeltaBroadcast implements ShouldBroadcastNow
{
    /** @param array<string, mixed> $delta */
    public function __construct(public string $userId, public array $delta) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("director.{$this->userId}")];
    }

    public function broadcastAs(): string
    {
        return 'director.delta';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->delta;
    }
}
