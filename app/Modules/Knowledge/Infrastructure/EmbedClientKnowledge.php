<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure;

use App\Modules\Knowledge\Application\IndexEmbeddings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Embeds a client's new current facts. Safe twice: vectors are unique per (fact, model, content). No-op without a configured provider. */
final class EmbedClientKnowledge implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $clientId) {}

    public function handle(IndexEmbeddings $index): void
    {
        $index->handle($this->clientId);
    }
}
