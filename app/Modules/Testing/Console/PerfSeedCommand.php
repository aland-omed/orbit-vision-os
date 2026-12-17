<?php

declare(strict_types=1);

namespace App\Modules\Testing\Console;

use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * p8.perf: a deterministic dataset for latency measurements: 10 clients, 50,000 events, runs, steps,
 * facts and documents. It runs only against the dedicated `orbit_perf` database and refuses every
 * other name (`orbit`, `orbit_testing*`, anything else), checked on the live connection.
 */
final class PerfSeedCommand extends Command
{
    public const DATABASE = 'orbit_perf';

    public const CLIENTS = 10;

    public const EVENTS = 50000;

    public const RUNS_PER_CLIENT = 30;

    public const FACTS_PER_CLIENT = 400;

    public const DOCUMENTS_PER_CLIENT = 20;

    public const USER_EMAIL = 'perf-producer@perf.invalid';

    protected $signature = 'orbit:perf:seed';

    protected $description = 'Seed the dedicated orbit_perf database with a deterministic 10-client, 50,000-event dataset (env ORBIT_PERF_PASSWORD sets the test producer password).';

    public function handle(DatabaseScope $scope): int
    {
        if (! self::allowedDatabase((string) DB::connection()->getDatabaseName())) {
            $this->error('Refused: orbit:perf:seed runs only against the '.self::DATABASE.' database.');

            return self::FAILURE;
        }
        $password = getenv('ORBIT_PERF_PASSWORD');
        if (! is_string($password) || strlen($password) < 12) {
            $this->error('Set ORBIT_PERF_PASSWORD (12+ characters) on the command line for the test producer user.');

            return self::FAILURE;
        }
        $seeded = $scope->runAsOwner(fn (): bool => DB::table('clients')->where('slug', 'like', 'perf-%')->exists());
        if ($seeded) {
            $this->error('Already seeded. To reseed, run migrate:fresh against '.self::DATABASE.' first.');

            return self::FAILURE;
        }
        /** @var list<array{key: string}> $roles */
        $roles = config('orbit.roles');
        $roleKeys = '{'.implode(',', array_column($roles, 'key')).'}';

        $started = microtime(true);
        $scope->runAsOwner(function () use ($password, $roleKeys): void {
            DB::table('users')->insert([
                'id' => '00000000-0000-4000-8000-0000000000a1', 'name' => 'Perf Producer', 'email' => self::USER_EMAIL,
                'role_rbac' => 'producer', 'password' => Hash::make($password), 'locale' => 'en', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $user = '00000000-0000-4000-8000-0000000000a1';
            $n = self::CLIENTS;

            DB::statement("insert into clients (id, name, slug, sector, city, languages, status, timezone, created_at, updated_at)
                select md5('perf-client-'||c)::uuid, 'Perf Client '||c, 'perf-client-'||c,
                       (array['restaurant','retail','clinic','real estate','education'])[1 + c % 5],
                       (array['Erbil','Duhok','Zakho','Kirkuk'])[1 + c % 4],
                       '[\"en\",\"ckb\"]'::jsonb, 'active', 'Asia/Baghdad', now(), now()
                from generate_series(0, ?) c", [$n - 1]);

            // Runs: per client, runs 0..3 are active (running, queued, blocked, awaiting_approval); the rest completed.
            DB::statement("insert into workflow_runs (id, client_id, definition_key, definition_version, status, trigger, budget_usd, cost_usd, idempotency_key, created_by, started_at, created_at, updated_at)
                select md5('perf-run-'||c||'-'||r)::uuid, md5('perf-client-'||c)::uuid, 'perf.workflow', 1,
                       (array['running','queued','blocked','awaiting_approval'])[r + 1] , '{}'::jsonb, 5, 0.25, 'perf-run-'||c||'-'||r, ?::uuid,
                       now() - (r * interval '1 hour'), now() - (r * interval '1 hour') - interval '1 minute', now()
                from generate_series(0, ?) c, generate_series(0, 3) r", [$user, $n - 1]);
            DB::statement("insert into workflow_runs (id, client_id, definition_key, definition_version, status, trigger, budget_usd, cost_usd, idempotency_key, created_by, started_at, finished_at, created_at, updated_at)
                select md5('perf-run-'||c||'-'||r)::uuid, md5('perf-client-'||c)::uuid, 'perf.workflow', 1,
                       'completed', '{}'::jsonb, 5, 0.25, 'perf-run-'||c||'-'||r, ?::uuid,
                       now() - (r * interval '3 hours'), now() - (r * interval '3 hours') + interval '10 minutes', now() - (r * interval '3 hours'), now()
                from generate_series(0, ?) c, generate_series(4, ?) r", [$user, $n - 1, self::RUNS_PER_CLIENT - 1]);

            // Steps: four per run. Active runs have step 1 in the run's active state, steps 2 and 3 pending.
            DB::statement("insert into run_steps (id, run_id, client_id, key, role_key, status, attempt, session_id, start_count, started_at, created_at, updated_at, max_budget_usd)
                select md5('perf-step-'||c||'-'||r||'-'||s)::uuid, md5('perf-run-'||c||'-'||r)::uuid, md5('perf-client-'||c)::uuid, 'step_'||s,
                       (?::text[])[1 + (c * 7 + r * 3 + s) % array_length(?::text[], 1)],
                       case when r >= 4 then 'completed'
                            when s = 0 then 'completed'
                            when s = 1 then (array['running','queued','blocked','running'])[r + 1]
                            else 'pending' end,
                       1, case when r < 4 and s = 1 and r = 0 then 'perf-session' else null end, case when r < 4 and s = 1 then 1 else 0 end,
                       now() - (r * interval '1 hour'), now() - (r * interval '1 hour') - interval '30 seconds', now(), 1.00
                from generate_series(0, ?) c, generate_series(0, ?) r, generate_series(0, 3) s", [$roleKeys, $roleKeys, $n - 1, self::RUNS_PER_CLIENT - 1]);

            // Events: a global sequence over ~87 days. Every 13th event is system-level (no client, run or step).
            DB::statement("insert into events (id, type, occurred_at, run_id, step_id, role_key, client_id, actor, summary, payload, source)
                select md5('perf-event-'||i)::uuid,
                       (array['run.created','step.queued','step.started','tool.invoked','tool.invoked','artifact.created','handoff.created','step.completed','approval.requested','tool.invoked','run.completed','system.ai_paused'])[1 + i % 12],
                       now() - ((?::int - i) * interval '150 seconds'),
                       case when i % 13 = 0 then null else md5('perf-run-'||(i % ?::int)||'-'||((i / 10) % ?::int))::uuid end,
                       case when i % 13 = 0 then null else md5('perf-step-'||(i % ?::int)||'-'||((i / 10) % ?::int)||'-'||(i % 4))::uuid end,
                       case when i % 13 = 0 then null else (?::text[])[1 + ((i % 10) * 7 + i % 4) % array_length(?::text[], 1)] end,
                       case when i % 13 = 0 then null else md5('perf-client-'||(i % ?::int))::uuid end,
                       'perf', 'perf event '||i, jsonb_build_object('i', i, 'tool', 'knowledge_search', 'note', repeat('x', 40)), 'laravel'
                from generate_series(1, ?) i
                order by i", [self::EVENTS, $n, self::RUNS_PER_CLIENT, $n, self::RUNS_PER_CLIENT, $roleKeys, $roleKeys, $n, self::EVENTS]);

            // Facts: 400 per client, 80 percent approved, the rest suspected; every 20th approved fact has a newer approved version.
            $vocab = "(array['opening hours','menu','delivery','price list','brand voice','target audience','location','tone','promotion','ramadan campaign','payment','contact','warranty','services','languages','competitor','catalog','booking'])";
            DB::statement("insert into client_facts (id, client_id, lineage_id, version, created_by, approved_by, approved_at, created_at, subject, attribute, value, locale, source_ref, checked_at, valid_from, valid_to, status)
                select md5('perf-fact-'||c||'-'||j)::uuid, md5('perf-client-'||c)::uuid, md5('perf-lineage-'||c||'-'||j)::uuid, 1, ?::uuid,
                       case when j % 10 < 8 then ?::uuid end, case when j % 10 < 8 then now() - interval '30 days' end, now() - ((j % 60) * interval '1 day'),
                       {$vocab}[1 + j % 18], {$vocab}[1 + (j * 5 + 3) % 18], jsonb_build_object('text', 'Perf value '||j||' for '||{$vocab}[1 + (j * 3) % 18]||' kebab shawarma sulaymaniyah'),
                       (array['en','ckb','ar'])[1 + j % 3], 'perf:source:'||j, now() - ((j % 60) * interval '1 day'),
                       null, case when j % 50 = 7 then now() + interval '30 days' end,
                       case when j % 10 < 8 then 'approved' else 'suspected' end
                from generate_series(0, ?) c, generate_series(0, ?) j", [$user, $user, $n - 1, self::FACTS_PER_CLIENT - 1]);
            DB::statement("insert into client_facts (id, client_id, lineage_id, version, parent_id, created_by, approved_by, approved_at, created_at, subject, attribute, value, locale, source_ref, checked_at, status)
                select md5('perf-fact-v2-'||c||'-'||j)::uuid, md5('perf-client-'||c)::uuid, md5('perf-lineage-'||c||'-'||j)::uuid, 2, md5('perf-fact-'||c||'-'||j)::uuid, ?::uuid, ?::uuid, now() - interval '5 days', now() - interval '5 days',
                       'revised', 'update', jsonb_build_object('text', 'Perf revised value '||j||' kebab'), 'en', 'perf:source:v2:'||j, now() - interval '5 days', 'approved'
                from generate_series(0, ?) c, generate_series(0, ?, 20) j
                where j % 10 < 8", [$user, $user, $n - 1, self::FACTS_PER_CLIENT - 1]);

            DB::statement("insert into client_documents (id, client_id, title, original_name, kind, mime, locale, storage_key, sha256, byte_length, status, created_by, created_at, updated_at)
                select md5('perf-doc-'||c||'-'||d)::uuid, md5('perf-client-'||c)::uuid, 'Perf document '||d, 'perf-'||d||'.pdf', 'pdf', 'application/pdf', 'en',
                       'perf/'||c||'/'||d||'.pdf', md5('perf-doc-'||c||'-'||d)||md5('perf-doc-sha-'||c||'-'||d), 1024 + d, 'uploaded', ?::uuid, now(), now()
                from generate_series(0, ?) c, generate_series(0, ?) d", [$user, $n - 1, self::DOCUMENTS_PER_CLIENT - 1]);
        });

        $counts = $scope->runAsOwner(fn (): array => ['clients' => DB::table('clients')->count(), 'events' => DB::table('events')->count(), 'runs' => DB::table('workflow_runs')->count(),
            'steps' => DB::table('run_steps')->count(), 'facts' => DB::table('client_facts')->count(), 'documents' => DB::table('client_documents')->count()]);
        $this->info(sprintf('Seeded in %.1fs: %s', microtime(true) - $started, json_encode($counts)));

        return self::SUCCESS;
    }

    public static function allowedDatabase(string $name): bool
    {
        return $name === self::DATABASE;
    }
}
