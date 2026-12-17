<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure;

use App\Modules\Knowledge\Application\ExtractDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Queued extraction of one document. Idempotent: a terminal document is left alone (see ExtractDocument). */
final class ExtractClientDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    public function __construct(public readonly string $clientId, public readonly string $documentId) {}

    public function handle(ExtractDocument $extract): void
    {
        $extract->handle($this->clientId, $this->documentId);
    }
}
