<?php

declare(strict_types=1);

namespace App\Modules\Testing\Console;

use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Shared\Domain\ClientId;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** p8.perf: a one-hour `knowledge:read` capability token for a seeded perf client, to measure `knowledge_search`. */
final class PerfTokenCommand extends Command
{
    protected $signature = 'orbit:perf:token {client=0 : Seeded client index, 0 to 9}';

    protected $description = 'Print a researcher knowledge:read capability token for a seeded orbit_perf client.';

    public function handle(IssueCapabilityToken $issue): int
    {
        if (! PerfSeedCommand::allowedDatabase((string) DB::connection()->getDatabaseName())) {
            $this->error('Refused: orbit:perf:token runs only against the '.PerfSeedCommand::DATABASE.' database.');

            return self::FAILURE;
        }
        $index = (int) $this->argument('client');
        $id = md5('perf-client-'.$index);
        $uuid = sprintf('%s-%s-%s-%s-%s', substr($id, 0, 8), substr($id, 8, 4), substr($id, 12, 4), substr($id, 16, 4), substr($id, 20, 12));
        $this->line($issue->handle(ClientId::fromString($uuid), 'researcher', [CapabilityScope::KnowledgeRead], ttlSeconds: 3600));

        return self::SUCCESS;
    }
}
