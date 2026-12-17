<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Director\Domain\DirectorBroadcaster;

/** Records `director.delta` messages instead of sending them. */
final class FakeDirectorBroadcaster implements DirectorBroadcaster
{
    /** @var list<array{user_id: string, delta: array<string, mixed>}> */
    public array $sent = [];

    public function send(string $userId, array $delta): void
    {
        $this->sent[] = ['user_id' => $userId, 'delta' => $delta];
    }

    /** @return list<array<string, mixed>> */
    public function deltas(string $type): array
    {
        return array_values(array_map(fn (array $s): array => $s['delta'], array_filter($this->sent, fn (array $s): bool => ($s['delta']['type'] ?? null) === $type)));
    }
}
