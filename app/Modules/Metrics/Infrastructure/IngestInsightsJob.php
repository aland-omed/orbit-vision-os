<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Infrastructure;

use App\Modules\Metrics\Application\IngestInsights;
use App\Modules\Metrics\Domain\InsightWindow;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Reads one live insights window. Safe to run twice (IngestInsights stores a window once). */
final class IngestInsightsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800];

    public function __construct(public readonly string $publicationId, public readonly string $window) {}

    public function uniqueId(): string
    {
        return "{$this->publicationId}:{$this->window}";
    }

    public function handle(IngestInsights $ingest, MetaInsightsSource $source, DatabaseScope $scope): void
    {
        $publication = $scope->runAsOwner(fn () => Publication::query()->find($this->publicationId));
        if ($publication instanceof Publication && $publication->status === 'published' && $publication->mode === 'live') {
            $ingest->handle($publication, InsightWindow::from($this->window), $source);
        }
    }
}
