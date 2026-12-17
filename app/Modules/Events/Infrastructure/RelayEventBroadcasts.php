<?php

declare(strict_types=1);

namespace App\Modules\Events\Infrastructure;

use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Outbox relay: broadcasts every committed event after the cursor (`system_flags`
 * `events.broadcast_cursor`) in `seq` order and advances the cursor after each one. Dispatched
 * after each recording commit and run every ten seconds by the scheduler, so a lost dispatch is
 * recovered. Because RecordEvent commits events in `seq` order, no event below the cursor can
 * appear later.
 *
 * One event can never stall the relay: an event whose publish request would be too large is sent
 * as a stub (`payload_omitted`), and an event whose full broadcast is rejected is retried as a stub.
 * Only a failing stub (Reverb unreachable) stops the batch, keeping the cursor at the last success.
 *
 * Safe to run twice: the cursor row is locked, and a repeated broadcast carries a `seq` clients
 * have already applied. The unique lock is released when processing starts, so a dispatch that
 * arrives during a run queues the next run instead of being dropped.
 */
final class RelayEventBroadcasts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const CURSOR_KEY = 'events.broadcast_cursor';

    public const BATCH = 200;

    /**
     * Reverb rejects HTTP publish requests over `max_request_size` (10,000 bytes by default,
     * headers included). The body is measured as the Pusher client encodes it (event data JSON
     * inside the request JSON); 6,000 bytes leaves room for headers and the auth query string.
     */
    public const MAX_PUBLISH_BODY_BYTES = 6_000;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [1, 5, 15];

    public int $uniqueFor = 30;

    public function handle(DatabaseScope $scope): void
    {
        do {
            $sent = DB::transaction(fn (): int => $scope->runAsOwner(function (): int {
                SystemFlag::query()->insertOrIgnore(['key' => self::CURSOR_KEY, 'value' => json_encode(['seq' => 0]), 'created_at' => now(), 'updated_at' => now()]);
                $flag = SystemFlag::query()->lockForUpdate()->findOrFail(self::CURSOR_KEY);
                $cursor = (int) ($flag->value['seq'] ?? 0);
                $events = Event::query()->where('seq', '>', $cursor)->orderBy('seq')->limit(self::BATCH)->get();

                $failure = null;
                foreach ($events as $event) {
                    try {
                        $this->send($event);
                    } catch (Throwable $e) {
                        $failure = $e;
                        break;
                    }
                    $cursor = $event->seq;
                }
                $flag->update(['value' => ['seq' => $cursor]]);
                if ($failure !== null) {
                    // Committed with the cursor at the last success; the scheduler retries the rest.
                    DB::afterCommit(fn () => Log::warning('event relay paused: broadcast unavailable', ['cursor' => $cursor, 'exception' => $failure::class, 'code' => (string) $failure->getCode()]));

                    return -1;
                }

                return $events->count();
            }));
        } while ($sent === self::BATCH);

        if ($sent === -1) {
            throw new RuntimeException('Event relay could not reach the broadcaster; it resumes on the next run.');
        }
    }

    /**
     * The message for one event: the full row, or a stub when the publish request would be too large.
     *
     * @return array<string, mixed>
     */
    public static function message(Event $event): array
    {
        $row = $event->present();

        return self::publishBodyBytes($row) > self::MAX_PUBLISH_BODY_BYTES ? self::stub($row) : $row;
    }

    /** @param array<string, mixed> $row */
    public static function publishBodyBytes(array $row): int
    {
        $channels = array_map(fn ($c): string => $c->name, (new OfficeEventBroadcast($row))->broadcastOn());

        return strlen((string) json_encode(['name' => 'office.event', 'data' => json_encode($row), 'channels' => $channels]));
    }

    private function send(Event $event): void
    {
        $message = self::message($event);
        try {
            broadcast(new OfficeEventBroadcast($message));
        } catch (Throwable $e) {
            if (($message['payload_omitted'] ?? false) === true) {
                throw $e;
            }
            Log::warning('event broadcast rejected; sending without payload', ['seq' => $event->seq, 'exception' => $e::class, 'code' => (string) $e->getCode()]);
            broadcast(new OfficeEventBroadcast(self::stub($message)));
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function stub(array $row): array
    {
        return ['payload' => new stdClass, 'payload_omitted' => true, 'summary' => mb_substr((string) ($row['summary'] ?? ''), 0, 200)] + $row;
    }
}
