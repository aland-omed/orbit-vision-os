<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Console;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Knowledge\Application\IndexEmbeddings;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Console\Command;

/** `php artisan orbit:knowledge:embed {client?}`: embeds new current facts. Reports not_configured without a key; writes nothing then. */
final class EmbedKnowledgeCommand extends Command
{
    protected $signature = 'orbit:knowledge:embed {client? : Client id; every client when omitted}';

    protected $description = 'Embed current approved facts that have no vector (needs OPENAI_API_KEY and the OpenAI billing opt-in)';

    public function handle(IndexEmbeddings $index, DatabaseScope $scope): int
    {
        $ids = $this->argument('client') !== null ? [(string) $this->argument('client')] : $scope->runAsOwner(fn (): array => Client::query()->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
        foreach ($ids as $id) {
            $this->line(json_encode(['client_id' => $id] + $index->handle($id), JSON_THROW_ON_ERROR));
        }

        return self::SUCCESS;
    }
}
