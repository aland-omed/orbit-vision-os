<?php

declare(strict_types=1);

namespace App\Modules\Events\Infrastructure;

use Illuminate\Support\Facades\Redis;
use Predis\Client;
use RuntimeException;

/**
 * Consumer-group access to the agent event stream. Raw commands keep the wire format identical to
 * what the Node agent service writes; the `streams` connection has no key prefix.
 *
 * Predis returns Redis errors instead of throwing, so every command goes through `command()`,
 * which raises them: a failed XADD to the dead-letter stream must never be followed by an XACK.
 */
final class AgentEventStream
{
    public function __construct(
        public readonly string $key,
        private readonly string $group,
        private readonly string $consumer,
    ) {}

    /** A stable consumer name per host and process role, so restarts do not pile up consumers. */
    public static function fromConfig(?string $consumer = null): self
    {
        return new self((string) config('orbit.events_stream'), (string) config('orbit.events_consumer_group'), $consumer ?? (string) gethostname());
    }

    /**
     * Moves dead-lettered entries back onto the stream (after the cause is fixed) and removes them
     * from the dead-letter stream. Returns how many were replayed.
     */
    public function replayDead(int $count): int
    {
        $dead = $this->command(['XRANGE', "{$this->key}:dead", '-', '+', 'COUNT', (string) $count]);
        $replayed = 0;
        foreach (is_array($dead) ? self::entries($dead, 0) : [] as $entry) {
            if (($entry['fields']['event'] ?? '') !== '') {
                $this->command(['XADD', $this->key, '*', 'event', $entry['fields']['event']]);
                $replayed++;
            }
            $this->command(['XDEL', "{$this->key}:dead", $entry['id']]);
        }

        return $replayed;
    }

    public function ensureGroup(): void
    {
        try {
            $this->command(['XGROUP', 'CREATE', $this->key, $this->group, '0', 'MKSTREAM']);
        } catch (RuntimeException $e) {
            if (! str_contains($e->getMessage(), 'BUSYGROUP')) {
                throw $e;
            }
        }
    }

    /**
     * New entries for this consumer. `$blockMs` 0 returns immediately (Redis treats BLOCK 0 as
     * "wait forever", so it is never sent).
     *
     * @return list<array{id: string, fields: array<string, string>, deliveries: int}>
     */
    public function readNew(int $count, int $blockMs): array
    {
        $block = $blockMs > 0 ? ['BLOCK', (string) $blockMs] : [];
        $reply = $this->command(['XREADGROUP', 'GROUP', $this->group, $this->consumer, 'COUNT', (string) $count, ...$block, 'STREAMS', $this->key, '>']);

        return is_array($reply) && isset($reply[0][1]) && is_array($reply[0][1]) ? self::entries($reply[0][1], 1) : [];
    }

    /**
     * Entries any consumer read but did not acknowledge within `$minIdleMs` (it crashed or the
     * entry failed), claimed for this consumer with their delivery counts.
     *
     * @return list<array{id: string, fields: array<string, string>, deliveries: int}>
     */
    public function claimStale(int $minIdleMs, int $count): array
    {
        $pending = $this->command(['XPENDING', $this->key, $this->group, 'IDLE', (string) $minIdleMs, '-', '+', (string) $count]);
        if (! is_array($pending) || $pending === []) {
            return [];
        }
        $deliveries = [];
        foreach ($pending as $row) {
            if (is_array($row) && is_string($row[0] ?? null)) {
                $deliveries[$row[0]] = (int) ($row[3] ?? 1) + 1; // this claim is one more delivery
            }
        }
        $claimed = $this->command(['XCLAIM', $this->key, $this->group, $this->consumer, (string) $minIdleMs, ...array_keys($deliveries)]);
        $entries = is_array($claimed) ? self::entries($claimed, 1) : [];

        return array_map(fn (array $e): array => ['deliveries' => $deliveries[$e['id']] ?? 1] + $e, $entries);
    }

    public function ack(string $id): void
    {
        $this->command(['XACK', $this->key, $this->group, $id]);
        $this->command(['HDEL', $this->notReadyKey(), $id]);
    }

    /** Hash of entries that arrived before their step's session was stored: id => fast tries. */
    public function notReadyKey(): string
    {
        return "{$this->key}:not_ready";
    }

    /** Counts one more fast try for an entry whose step is not ready; returns the count. */
    public function markNotReady(string $id): int
    {
        $tries = (int) $this->command(['HINCRBY', $this->notReadyKey(), $id, '1']);
        $this->command(['EXPIRE', $this->notReadyKey(), '86400']);

        return $tries;
    }

    public function hasNotReady(): bool
    {
        return (int) $this->command(['HLEN', $this->notReadyKey()]) > 0;
    }

    /**
     * Entries waiting for their step's session that have used at most `$maxTries` fast tries and
     * have been idle `$minIdleMs`, claimed for this consumer **without** counting a delivery
     * (`RETRYCOUNT` keeps the counter), so fast retries never use up the delivery limit. Ids that
     * are no longer pending are forgotten.
     *
     * @return list<array{id: string, fields: array<string, string>, deliveries: int}>
     */
    public function claimNotReady(int $minIdleMs, int $maxTries, int $count): array
    {
        $marked = self::pairs(is_array($raw = $this->command(['HGETALL', $this->notReadyKey()])) ? $raw : []);
        if ($marked === []) {
            return [];
        }
        $entries = [];
        foreach (array_slice($marked, 0, $count, true) as $id => $tries) {
            $id = (string) $id;
            $pending = $this->command(['XPENDING', $this->key, $this->group, $id, $id, '1']);
            $row = is_array($pending) && is_array($pending[0] ?? null) ? $pending[0] : null;
            if ($row === null || ($row[0] ?? null) !== $id) {
                $this->command(['HDEL', $this->notReadyKey(), $id]); // acknowledged elsewhere

                continue;
            }
            if ((int) (is_scalar($tries) ? $tries : 0) > $maxTries || (int) ($row[2] ?? 0) < $minIdleMs) {
                continue; // the normal path takes it over, or it is not due yet
            }
            $deliveries = (int) ($row[3] ?? 1);
            $claimed = $this->command(['XCLAIM', $this->key, $this->group, $this->consumer, (string) $minIdleMs, $id, 'RETRYCOUNT', (string) $deliveries]);
            foreach (is_array($claimed) ? self::entries($claimed, $deliveries) : [] as $entry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /** @param array<string, string> $fields */
    public function deadLetter(string $id, array $fields, string $reason): void
    {
        $this->command(['XADD', "{$this->key}:dead", 'MAXLEN', '~', '10000', '*', 'source_id', $id, 'reason', $reason, 'event', $fields['event'] ?? '']);
        $this->command(['HDEL', $this->notReadyKey(), $id]);
    }

    /**
     * Drops acknowledged history: keeps everything from the oldest unacknowledged entry, or from the
     * group's last delivered entry when nothing is pending.
     */
    public function trim(): void
    {
        $summary = $this->command(['XPENDING', $this->key, $this->group]);
        $minId = is_array($summary) && (int) ($summary[0] ?? 0) > 0 && is_string($summary[1] ?? null) ? $summary[1] : null;
        if ($minId === null) {
            $groups = $this->command(['XINFO', 'GROUPS', $this->key]);
            foreach (is_array($groups) ? $groups : [] as $group) {
                $info = self::pairs(is_array($group) ? $group : []);
                if (($info['name'] ?? null) === $this->group && is_string($info['last-delivered-id'] ?? null)) {
                    $minId = $info['last-delivered-id'];
                }
            }
        }
        if ($minId !== null && $minId !== '0-0') {
            $this->command(['XTRIM', $this->key, 'MINID', $minId]);
        }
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
     * @return list<array{id: string, fields: array<string, string>, deliveries: int}>
     */
    private static function entries(array $raw, int $deliveries): array
    {
        $out = [];
        foreach ($raw as $entry) {
            if (! is_array($entry) || ! is_string($entry[0] ?? null) || ! is_array($entry[1] ?? null)) {
                continue;
            }
            $out[] = ['id' => $entry[0], 'fields' => array_map(fn (mixed $v): string => is_scalar($v) ? (string) $v : '', self::pairs($entry[1])), 'deliveries' => $deliveries];
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $flat
     * @return array<string, mixed>
     */
    private static function pairs(array $flat): array
    {
        $out = [];
        for ($i = 0; $i + 1 < count($flat); $i += 2) {
            $out[is_scalar($flat[$i]) ? (string) $flat[$i] : ''] = $flat[$i + 1];
        }

        return $out;
    }
}
