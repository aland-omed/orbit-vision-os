<?php

declare(strict_types=1);

namespace App\Modules\Director\Infrastructure;

use Illuminate\Support\Facades\Redis;
use Predis\Client;
use RuntimeException;

/**
 * Consumer-group access to the per-user Director streams `orbit:director:{user_id}` written by the
 * agent service (docs/PROTOCOLS.md section 10), on the `streams` connection (no key prefix). Like
 * AgentEventStream, every command goes through `command()`, which raises Redis errors, so a failed
 * dead-letter write is never followed by an acknowledgement.
 */
final class DirectorDeltaStream
{
    public function __construct(
        public readonly string $prefix,
        private readonly string $group,
        private readonly string $consumer,
    ) {}

    public static function fromConfig(?string $consumer = null): self
    {
        return new self((string) config('orbit.director.stream_prefix'), (string) config('orbit.director.consumer_group'), $consumer ?? (string) gethostname());
    }

    public function key(string $userId): string
    {
        return $this->prefix.strtolower($userId);
    }

    public function deadKey(): string
    {
        return $this->prefix.'dead';
    }

    /** The user a stream key belongs to, or null for a key that is not a user stream. */
    public function userOf(string $key): ?string
    {
        if (! str_starts_with($key, $this->prefix)) {
            return null;
        }
        $user = substr($key, strlen($this->prefix));

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $user) === 1 ? $user : null;
    }

    public function ensureGroup(string $key): void
    {
        try {
            $this->command(['XGROUP', 'CREATE', $key, $this->group, '0', 'MKSTREAM']);
        } catch (RuntimeException $e) {
            if (! str_contains($e->getMessage(), 'BUSYGROUP')) {
                throw $e;
            }
        }
    }

    /**
     * New entries across the given streams. `$blockMs` 0 returns immediately.
     *
     * @param  list<string>  $keys
     * @return list<array{key: string, id: string, fields: array<string, string>, deliveries: int}>
     */
    public function readNew(array $keys, int $count, int $blockMs): array
    {
        if ($keys === []) {
            return [];
        }
        $block = $blockMs > 0 ? ['BLOCK', (string) $blockMs] : [];
        $reply = $this->command(['XREADGROUP', 'GROUP', $this->group, $this->consumer, 'COUNT', (string) $count, ...$block, 'STREAMS', ...$keys, ...array_fill(0, count($keys), '>')]);
        $out = [];
        foreach (is_array($reply) ? $reply : [] as $stream) {
            if (is_array($stream) && is_string($stream[0] ?? null) && is_array($stream[1] ?? null)) {
                foreach (self::entries($stream[1]) as $entry) {
                    $out[] = ['key' => $stream[0], 'deliveries' => 1] + $entry;
                }
            }
        }

        return $out;
    }

    /**
     * Entries read but not acknowledged within `$minIdleMs`, claimed for this consumer.
     *
     * @return list<array{key: string, id: string, fields: array<string, string>, deliveries: int}>
     */
    public function claimStale(string $key, int $minIdleMs, int $count): array
    {
        $pending = $this->command(['XPENDING', $key, $this->group, 'IDLE', (string) $minIdleMs, '-', '+', (string) $count]);
        if (! is_array($pending) || $pending === []) {
            return [];
        }
        $deliveries = [];
        foreach ($pending as $row) {
            if (is_array($row) && is_string($row[0] ?? null)) {
                $deliveries[$row[0]] = (int) ($row[3] ?? 1) + 1;
            }
        }
        $claimed = $this->command(['XCLAIM', $key, $this->group, $this->consumer, (string) $minIdleMs, ...array_keys($deliveries)]);

        return array_map(fn (array $e): array => ['key' => $key, 'deliveries' => $deliveries[$e['id']] ?? 1] + $e, is_array($claimed) ? self::entries($claimed) : []);
    }

    public function ack(string $key, string $id): void
    {
        $this->command(['XACK', $key, $this->group, $id]);
    }

    /** @param array<string, string> $fields */
    public function deadLetter(string $key, string $id, array $fields, string $reason): void
    {
        $this->command(['XADD', $this->deadKey(), 'MAXLEN', '~', '10000', '*', 'stream', $key, 'source_id', $id, 'reason', $reason, 'delta', $fields['delta'] ?? '']);
    }

    /** @param list<string> $args */
    private function command(array $args): mixed
    {
        $client = Redis::connection('streams')->client();
        if (! $client instanceof Client) {
            throw new RuntimeException('The streams Redis connection must use the predis client.');
        }
        $error = false;
        $reply = $client->executeRaw($args, $error);
        if ($error) {
            throw new RuntimeException("Redis {$args[0]} failed: ".(is_scalar($reply) ? (string) $reply : 'error'));
        }

        return $reply;
    }

    /**
     * @param  array<mixed>  $raw
     * @return list<array{id: string, fields: array<string, string>}>
     */
    private static function entries(array $raw): array
    {
        $out = [];
        foreach ($raw as $entry) {
            if (! is_array($entry) || ! is_string($entry[0] ?? null) || ! is_array($entry[1] ?? null)) {
                continue;
            }
            $fields = [];
            for ($i = 0; $i + 1 < count($entry[1]); $i += 2) {
                $fields[is_scalar($entry[1][$i]) ? (string) $entry[1][$i] : ''] = is_scalar($entry[1][$i + 1]) ? (string) $entry[1][$i + 1] : '';
            }
            $out[] = ['id' => $entry[0], 'fields' => $fields];
        }

        return $out;
    }
}
