<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Console;

use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Publishing\Infrastructure\PublishPublicationJob;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Dispatches the adapter call for every due `scheduled` publication and resumes stuck `publishing` ones. */
final class PublishDueCommand extends Command
{
    protected $signature = 'orbit:publish:due';

    protected $description = 'Dispatch publications that are due (approved or covered by a standing policy).';

    public function handle(DatabaseScope $scope): int
    {
        $now = CarbonImmutable::now();
        $ids = $scope->runAsOwner(fn (): array => Publication::query()
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'scheduled')->where('scheduled_for', '<=', $now))
                ->orWhere(fn ($q) => $q->where('status', 'publishing')->where('updated_at', '<', $now->subMinutes(15))))
            ->orderBy('scheduled_for')->limit(100)->pluck('id')->all());
        foreach ($ids as $id) {
            PublishPublicationJob::dispatch((string) $id);
        }
        $this->info(count($ids).' publication(s) dispatched.');

        return self::SUCCESS;
    }
}
