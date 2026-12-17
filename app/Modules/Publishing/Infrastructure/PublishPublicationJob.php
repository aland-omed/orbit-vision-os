<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Infrastructure;

use App\Modules\Publishing\Application\PublishPublication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Queued W9 adapter call. Safe to run twice (PublishPublication locks and checks the status).
 * Only `TransportFailure` escapes the action, so only transport errors are retried.
 */
final class PublishPublicationJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public int $uniqueFor = 900;

    public function __construct(public readonly string $publicationId) {}

    public function uniqueId(): string
    {
        return $this->publicationId;
    }

    public function handle(PublishPublication $publish): void
    {
        $publish->handle($this->publicationId);
    }

    public function failed(?Throwable $e): void
    {
        app(PublishPublication::class)->fail($this->publicationId, $e?->getMessage() ?? 'unknown');
    }
}
