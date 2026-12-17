<?php

declare(strict_types=1);

namespace App\Modules\Testing\Console;

use App\Modules\Events\Application\GetOfficeEvents;
use App\Modules\Events\Application\GetOfficeSnapshot;
use App\Modules\Knowledge\Application\SearchKnowledge;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Console\Command;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * p8.perf: captures the SELECT statements the three hot endpoints run and prints `EXPLAIN (ANALYZE, BUFFERS)`
 * for each, executed through the runtime role inside the same row-level-security scope as the endpoint, so the
 * plans include the RLS predicates. Runs only against `orbit_perf`.
 */
final class PerfExplainCommand extends Command
{
    protected $signature = 'orbit:perf:explain';

    protected $description = 'Print EXPLAIN (ANALYZE, BUFFERS) for the snapshot, events backfill and knowledge search queries on orbit_perf.';

    public function handle(DatabaseScope $scope): int
    {
        if (! PerfSeedCommand::allowedDatabase((string) DB::connection()->getDatabaseName())) {
            $this->error('Refused: orbit:perf:explain runs only against the '.PerfSeedCommand::DATABASE.' database.');

            return self::FAILURE;
        }
        $client = md5('perf-client-0');
        $clientId = ClientId::fromString(sprintf('%s-%s-%s-%s-%s', substr($client, 0, 8), substr($client, 8, 4), substr($client, 12, 4), substr($client, 16, 4), substr($client, 20, 12)));

        $this->section('snapshot (producer user: owner-wide scope)', 'owner', null, $scope, fn () => app(GetOfficeSnapshot::class)->handle());
        $this->section('events backfill (after=24000, limit=200)', 'owner', null, $scope, fn () => app(GetOfficeEvents::class)->handle(24000, null, null, 200));
        foreach (['kebab shawarma', 'opening hours', '*'] as $query) {
            $this->section("knowledge_search \"{$query}\" (client-scoped token)", 'client', $clientId, $scope, fn () => app(SearchKnowledge::class)->handle($query, SearchKnowledge::KINDS, 5, null));
        }

        return self::SUCCESS;
    }

    /** @param  \Closure(): mixed  $call */
    private function section(string $title, string $mode, ?ClientId $clientId, DatabaseScope $scope, \Closure $call): void
    {
        $captured = [];
        DB::listen(function (QueryExecuted $q) use (&$captured): void {
            $sql = ltrim($q->sql);
            if (preg_match('/^(select|with)\b/i', $sql) === 1 && ! str_contains($sql, 'set_config')) {
                $captured[] = DB::connection()->getQueryGrammar()->substituteBindingsIntoRawSql($q->sql, $q->connection->prepareBindings($q->bindings));
            }
        });
        $this->scoped($mode, $clientId, $scope, $call);
        $this->line('');
        $this->line(str_repeat('=', 100));
        $this->line("## {$title}");
        foreach ($captured as $i => $sql) {
            $this->line('');
            $this->line('-- query '.($i + 1));
            $this->line($sql);
            foreach ($this->scoped($mode, $clientId, $scope, fn (): array => DB::select('explain (analyze, buffers) '.$sql)) as $row) {
                $this->line((string) ((array) $row)['QUERY PLAN']);
            }
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function scoped(string $mode, ?ClientId $clientId, DatabaseScope $scope, \Closure $callback): mixed
    {
        return $mode === 'client' && $clientId !== null ? $scope->runAsClient($clientId, $callback) : $scope->runAsOwner($callback);
    }
}
