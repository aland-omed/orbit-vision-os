<?php

declare(strict_types=1);

namespace App\Modules\Director\Infrastructure;

use App\Modules\Director\Domain\DirectorAgent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the agent service to abort a Director turn (`POST /director/interrupt`, key
 * `director:{turn_id}:interrupt`). Safe to run twice. If it never gets through, the turn's token
 * is already revoked, so the session can no longer call a tool, and the consumer drops its deltas.
 */
final class InterruptDirectorAgentTurn implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [2, 10, 30];

    public function __construct(public readonly string $userId, public readonly string $turnId) {}

    public function handle(DirectorAgent $agent): void
    {
        $agent->interruptTurn($this->userId, $this->turnId, "director:{$this->turnId}:interrupt");
    }
}
