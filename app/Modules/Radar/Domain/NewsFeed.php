<?php

declare(strict_types=1);

namespace App\Modules\Radar\Domain;

/** The Kurdistan24 RSS source of W10. `status()` says plainly when it is not available (rule 8). */
interface NewsFeed
{
    /** @return array{state: 'ok'|'not_available', reason: string|null} */
    public function status(): array;

    /** @return list<FeedItem> */
    public function items(int $limit): array;
}
