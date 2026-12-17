<?php

declare(strict_types=1);

namespace App\Modules\Events\Application;

use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Events\Infrastructure\RelayEventBroadcasts;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Appends an event inside the caller's transaction (or its own).
 *
 * Ordering: a transaction-scoped advisory lock is taken before the insert, so event-writing
 * transactions commit in `seq` order. A reader that has seen seq N can never later miss a
 * committed seq below N, which is what makes `after=` backfill and the relay cursor exact.
 * The lock is held until the caller's transaction ends: record events as the last write of a
 * transaction and keep such transactions short (docs/PROTOCOLS.md). Taking it last also avoids
 * lock-order deadlocks with row locks; the wait is bounded by LOCK_WAIT.
 *
 * Delivery: the relay is dispatched after commit and also runs on a schedule, so a lost dispatch
 * is recovered. Recording the same event id twice stores it once.
 *
 * Callers are trusted Laravel code and must have derived `clientId` from the database, never from
 * an agent's claim; the insert runs under owner scope so system events with no client can be written.
 */
final readonly class RecordEvent
{
    /** Arbitrary constant naming the events ordering lock. */
    public const ORDER_LOCK = 7_302_113_001;

    /** Longest wait for the ordering lock; a stuck event writer fails the caller instead of the agency. */
    public const LOCK_WAIT = '5s';

    public function __construct(private DatabaseScope $scope) {}

    public function handle(EventData $data): Event
    {
        return DB::transaction(fn (): Event => $this->scope->runAsOwner(function () use ($data): Event {
            // Wait at most LOCK_WAIT for the ordering lock, then restore the caller's lock_timeout.
            $previous = DB::selectOne("select current_setting('lock_timeout') as v")->v;
            DB::select("select set_config('lock_timeout', ?, true)", [self::LOCK_WAIT]);
            DB::select('select pg_advisory_xact_lock(?)', [self::ORDER_LOCK]);
            DB::select("select set_config('lock_timeout', ?, true)", [$previous]);
            $id = $data->id ?? (string) Str::uuid7();
            $inserted = DB::selectOne(
                'insert into events (id, type, occurred_at, run_id, step_id, role_key, client_id, actor, summary, payload, source)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?)
                 on conflict (id) do nothing
                 returning seq',
                [
                    $id,
                    $data->type->value,
                    ($data->occurredAt ?? CarbonImmutable::now())->toIso8601ZuluString('microsecond'),
                    $data->runId,
                    $data->stepId,
                    $data->roleKey,
                    $data->clientId?->value,
                    $data->actor,
                    $data->summary,
                    json_encode((object) $data->payload, JSON_THROW_ON_ERROR),
                    $data->source->value,
                ],
            );

            if ($inserted !== null) {
                RelayEventBroadcasts::dispatch()->afterCommit();
            }

            return Event::query()->where('id', $id)->sole();
        }));
    }
}
