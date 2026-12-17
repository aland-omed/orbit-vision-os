<?php

declare(strict_types=1);

namespace App\Modules\Events\Console;

use App\Modules\Events\Application\ConsumeAgentEvents;
use App\Modules\Events\Infrastructure\AgentEventStream;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Long-running consumer (`events` in Procfile.dev). Stops on SIGINT or SIGTERM after the current
 * blocking read (at most --block ms) and batch finish. A failing batch is logged and retried with
 * backoff instead of killing the process.
 */
final class ConsumeAgentEventsCommand extends Command
{
    protected $signature = 'orbit:events:consume {--once : Process one batch and exit} {--block=5000 : Milliseconds to wait for new entries} {--consumer= : Consumer name (default: host name; host name plus "-once" with --once)}';

    protected $description = 'Persist agent service events from the Redis Stream into the events table';

    private bool $stop = false;

    public function handle(ConsumeAgentEvents $consume): int
    {
        $block = (int) $this->option('block');
        if ($block < 1) {
            $this->error('--block must be at least 1 ms (Redis treats 0 as wait forever).');

            return self::INVALID;
        }
        $consumer = (string) ($this->option('consumer') ?: gethostname().($this->option('once') ? '-once' : ''));
        $stream = AgentEventStream::fromConfig($consumer);
        $backoff = 1;
        $this->trap([SIGINT, SIGTERM], function (): void {
            $this->stop = true;
        });

        do {
            try {
                $stats = $consume->handle($stream, blockMs: $this->option('once') ? 0 : $block);
                $backoff = 1;
                if (array_sum($stats) > 0) {
                    $this->line(json_encode(['msg' => 'agent events batch', ...$stats], JSON_THROW_ON_ERROR));
                }
            } catch (Throwable $e) {
                Log::error('agent event consumer batch failed', ['exception' => $e::class, 'code' => (string) $e->getCode(), 'retry_in_s' => $backoff]);
                if ($this->option('once')) {
                    return self::FAILURE;
                }
                sleep($backoff);
                $backoff = min($backoff * 2, 30);
            }
        } while (! $this->option('once') && ! $this->stop);

        return self::SUCCESS;
    }
}
