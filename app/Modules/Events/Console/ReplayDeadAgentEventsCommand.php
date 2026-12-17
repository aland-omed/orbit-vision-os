<?php

declare(strict_types=1);

namespace App\Modules\Events\Console;

use App\Modules\Events\Infrastructure\AgentEventStream;
use Illuminate\Console\Command;

/** Re-queues dead-lettered agent events once their cause is fixed; event ids keep this idempotent. */
final class ReplayDeadAgentEventsCommand extends Command
{
    protected $signature = 'orbit:events:replay-dead {--count=1000 : Maximum entries to replay}';

    protected $description = 'Move entries from orbit:events:dead back onto the agent event stream';

    public function handle(): int
    {
        $replayed = AgentEventStream::fromConfig()->replayDead(max(1, (int) $this->option('count')));
        $this->line(json_encode(['msg' => 'dead letters replayed', 'replayed' => $replayed], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
