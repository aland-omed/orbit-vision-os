<?php

declare(strict_types=1);

namespace App\Modules\Events\Infrastructure;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Sent by RelayEventBroadcasts (already on the queue), so it broadcasts immediately.
 * Clients apply events in `seq` order and ignore a `seq` they have already applied.
 */
final readonly class OfficeEventBroadcast implements ShouldBroadcastNow
{
    /** @param array<string, mixed> $event */
    public function __construct(public array $event) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('office')];
        if (is_string($this->event['run_id'] ?? null)) {
            $channels[] = new PrivateChannel("run.{$this->event['run_id']}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'office.event';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->event;
    }
}
