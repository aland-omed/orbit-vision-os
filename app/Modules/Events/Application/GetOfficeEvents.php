<?php

declare(strict_types=1);

namespace App\Modules\Events\Application;

use App\Modules\Events\Infrastructure\Event;
use Carbon\CarbonImmutable;

/** Backfill (`after`) and replay (`from`, `to`) in `seq` order. */
final class GetOfficeEvents
{
    public const MAX_LIMIT = 500;

    /** @return array{events: list<array<string, mixed>>, last_seq: int, has_more: bool} */
    public function handle(int $after = 0, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null, int $limit = 200): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $query = Event::query()->where('seq', '>', $after)->orderBy('seq')->limit($limit + 1);
        if ($from !== null) {
            $query->where('occurred_at', '>=', $from);
        }
        if ($to !== null) {
            $query->where('occurred_at', '<', $to);
        }
        $rows = $query->get();
        $hasMore = $rows->count() > $limit;
        $events = array_values($rows->take($limit)->map(fn (Event $e): array => $e->present())->all());

        return [
            'events' => $events,
            'last_seq' => $events === [] ? $after : (int) end($events)['seq'],
            'has_more' => $hasMore,
        ];
    }
}
