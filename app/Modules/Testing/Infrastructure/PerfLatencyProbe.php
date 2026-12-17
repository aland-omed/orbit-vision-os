<?php

declare(strict_types=1);

namespace App\Modules\Testing\Infrastructure;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Redis;

/** p8.perf: a no-op job that records how long it waited between dispatch and start. Safe to run twice. */
final class PerfLatencyProbe implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $key, public readonly float $dispatchedAt) {}

    public function handle(): void
    {
        Redis::rpush($this->key, (string) (microtime(true) - $this->dispatchedAt));
        Redis::expire($this->key, 300);
    }
}
