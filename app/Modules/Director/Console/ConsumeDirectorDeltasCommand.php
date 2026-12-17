<?php

declare(strict_types=1);

namespace App\Modules\Director\Console;

use App\Modules\Director\Application\ConsumeDirectorDeltas;
use App\Modules\Director\Infrastructure\DirectorDeltaStream;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Long-running consumer of the Director streams (`orbit:director:{user_id}`). Stops on SIGINT or
 * SIGTERM after the current blocking read and batch. A failing batch is logged and retried with
 * backoff instead of killing the process.
 */
final class ConsumeDirectorDeltasCommand extends Command
{
    protected $signature = 'orbit:director:consume {--once : Process one batch and exit} {--block=2000 : Milliseconds to wait for new entries} {--consumer= : Consumer name (default: host name; plus "-once" with --once)}';

    protected $description = 'Broadcast Director deltas from the per-user Redis Streams on director.{user} channels';

    private bool $stop = false;

    public function handle(ConsumeDirectorDeltas $consume): int
    {
        $block = (int) $this->option('block');
        if ($block < 1) {
            $this->error('--block must be at least 1 ms (Redis treats 0 as wait forever).');

            return self::INVALID;
        }
        $stream = DirectorDeltaStream::fromConfig((string) ($this->option('consumer') ?: gethostname().($this->option('once') ? '-once' : '')));
        $backoff = 1;
        $this->trap([SIGINT, SIGTERM], function (): void {
            $this->stop = true;
        });

        do {
            try {
                $stats = $consume->handle($stream, blockMs: $this->option('once') ? 0 : $block);
                $backoff = 1;
                if (array_sum($stats) > 0) {
                    $this->line(json_encode(['msg' => 'director deltas batch', ...$stats], JSON_THROW_ON_ERROR));
                }
            } catch (Throwable $e) {
                Log::error('director delta consumer batch failed', ['exception' => $e::class, 'code' => (string) $e->getCode(), 'retry_in_s' => $backoff]);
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
