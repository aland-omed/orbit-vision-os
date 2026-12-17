<?php

declare(strict_types=1);

namespace App\Modules\Testing\Console;

use App\Modules\Testing\Infrastructure\PerfLatencyProbe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * p8.perf: dispatch-to-start latency. Dispatches no-op probe jobs one at a time and reads back when each
 * started. It refuses to run unless both the database is `orbit_perf` and the Redis and Horizon prefixes
 * were overridden, so the probes can never land on the running system's queue.
 */
final class PerfQueueCommand extends Command
{
    protected $signature = 'orbit:perf:queue {count=100 : Probe jobs to dispatch} {--gap-ms=150 : Pause between probes}';

    protected $description = 'Measure queue dispatch-to-start latency with no-op probe jobs on an isolated Redis prefix.';

    public function handle(): int
    {
        $redisPrefix = (string) config('database.redis.options.prefix');
        $horizonPrefix = (string) config('horizon.prefix');
        if (! PerfSeedCommand::allowedDatabase((string) DB::connection()->getDatabaseName())
            || ! str_starts_with($redisPrefix, 'perf-') || ! str_starts_with($horizonPrefix, 'perf_')) {
            $this->error('Refused: needs DB_DATABASE=orbit_perf, REDIS_PREFIX=perf-..., HORIZON_PREFIX=perf_... so probes stay off the real queue.');

            return self::FAILURE;
        }
        $count = max(1, (int) $this->argument('count'));
        $run = (string) Str::uuid7();
        $key = 'perf:latency:'.$run;
        for ($i = 0; $i < $count; $i++) {
            dispatch(new PerfLatencyProbe($key, microtime(true)));
            usleep(((int) $this->option('gap-ms')) * 1000);
        }
        $deadline = microtime(true) + 30;
        while (Redis::llen($key) < $count && microtime(true) < $deadline) {
            usleep(50_000);
        }
        /** @var list<string> $raw */
        $raw = Redis::lrange($key, 0, -1);
        Redis::del($key);
        $ms = array_map(fn (string $v): float => (float) $v * 1000, $raw);
        sort($ms);
        $at = fn (float $q): float => $ms === [] ? -1.0 : round($ms[min(count($ms) - 1, (int) ceil($q * count($ms)) - 1)], 1);
        $this->line((string) json_encode([
            'probes' => $count, 'started' => count($ms), 'p50_ms' => $at(0.50), 'p95_ms' => $at(0.95), 'p99_ms' => $at(0.99), 'max_ms' => $ms === [] ? -1 : round(end($ms), 1),
        ]));

        return count($ms) === $count ? self::SUCCESS : self::FAILURE;
    }
}
