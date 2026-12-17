<?php

declare(strict_types=1);

use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('shows no client rows when no scope is set', function (): void {
    makeClient('Client A');

    expect(DB::select('select id from clients'))->toBe([])
        ->and(DB::select('select id from client_members'))->toBe([]);
});

it('runs tests as a role that cannot bypass row-level security', function (): void {
    $role = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user');

    expect($role->rolsuper)->toBeFalse()->and($role->rolbypassrls)->toBeFalse();
});

it('forces row-level security on every table with a client_id column', function (): void {
    $rows = DB::select(<<<'SQL'
        select c.relname, c.relrowsecurity, c.relforcerowsecurity
        from information_schema.columns col
        join pg_class c on c.relname = col.table_name
        join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
        where col.table_schema = 'public' and col.column_name = 'client_id'
        SQL);

    expect(collect($rows)->pluck('relname')->sort()->values()->all())
        ->toBe(['ad_accounts', 'ad_budgets', 'ad_campaigns', 'ad_changes', 'approvals', 'artifacts', 'assignment_messages', 'blockers', 'brand_kits', 'capability_tokens', 'client_assets', 'client_contacts', 'client_documents', 'client_facts', 'client_members', 'client_memory_requests', 'connected_accounts', 'consultations', 'context_packs', 'contract_deliverables', 'contracts', 'cost_ledger', 'deliverable_ledger', 'design_specs', 'embeddings', 'eval_cases', 'eval_results', 'events', 'execution_reservations', 'export_sets', 'external_approvals', 'footage_assets', 'generated_images', 'glossaries', 'handoffs', 'image_reservations', 'intel_requests', 'lesson_candidates', 'lessons', 'metric_anomalies', 'metric_baselines', 'oauth_states', 'occasion_announcements', 'occasion_verifications', 'occasions', 'opportunities', 'originality_checks', 'policies', 'production_assignments', 'publication_metrics', 'publications', 'qa_checks', 'qa_reviews', 'radar_digests', 'render_jobs', 'reports', 'research_sources', 'review_pack_items', 'review_packs', 'revision_requests', 'run_steps', 'step_sessions', 'template_tasks', 'template_versions', 'templates', 'work_item_dependencies', 'work_items', 'workflow_continuations', 'workflow_runs']);
    foreach ($rows as $row) {
        expect($row->relrowsecurity)->toBeTrue("{$row->relname} rls")->and($row->relforcerowsecurity)->toBeTrue("{$row->relname} force");
    }
    $clients = DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'clients'");
    expect($clients->relrowsecurity)->toBeTrue()->and($clients->relforcerowsecurity)->toBeTrue();
});

it('keeps events append-only even for owner scope', function (): void {
    asOwner(function (): void {
        DB::table('events')->insert([
            'id' => (string) Str::uuid7(), 'type' => 'system.ai_paused', 'occurred_at' => now(),
            'actor' => 'system', 'summary' => 'paused', 'payload' => '{}', 'source' => 'laravel',
        ]);

        foreach (["update events set summary = 'changed'", 'delete from events', 'truncate events'] as $sql) {
            expect(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class, 'permission denied');
        }
        expect(DB::table('events')->value('summary'))->toBe('paused');
    });
});

it('gives the runtime role DML only, and no access to transcripts', function (): void {
    $can = fn (string $role, string $table, string $privilege): bool => DB::selectOne(
        'select has_table_privilege(?, ?, ?) as ok', [$role, $table, $privilege])->ok;

    expect(DB::selectOne("select has_schema_privilege('orbit_app', 'public', 'create') as ok")->ok)->toBeFalse()
        ->and($can('orbit_app', 'clients', 'select'))->toBeTrue()
        ->and($can('orbit_app', 'clients', 'truncate'))->toBeFalse()
        ->and($can('orbit_app', 'events', 'insert'))->toBeTrue()
        ->and($can('orbit_app', 'events', 'update'))->toBeFalse()
        ->and($can('orbit_app', 'session_transcripts', 'select'))->toBeFalse()
        ->and(DB::selectOne("select tableowner from pg_tables where tablename = 'clients'")->tableowner)->toBe('orbit_migrator')
        ->and(fn () => DB::transaction(fn () => DB::statement('alter table clients disable row level security')))->toThrow(QueryException::class, 'must be owner');
});

it('grants the session store role only the transcripts table', function (): void {
    $can = fn (string $table, string $privilege): bool => DB::selectOne(
        "select has_table_privilege('orbit_sessions', ?, ?) as ok", [$table, $privilege])->ok;

    foreach (['select', 'insert', 'update', 'delete'] as $privilege) {
        expect($can('session_transcripts', $privilege))->toBeTrue($privilege);
    }
    $tables = collect(DB::select("select tablename from pg_tables where schemaname = 'public' and tablename <> 'session_transcripts'"))->pluck('tablename');
    expect($tables)->not->toBeEmpty();
    foreach ($tables as $table) {
        foreach (['select', 'insert', 'update', 'delete', 'truncate'] as $privilege) {
            expect($can($table, $privilege))->toBeFalse("{$table} {$privilege}");
        }
    }
});

it('hides agency-wide rows (null client) from a client scope', function (): void {
    $a = makeClient('Client A');
    asOwner(fn () => WorkflowRun::query()->create([
        'client_id' => null, 'definition_key' => 'w12_portfolio', 'status' => 'running',
        'budget_usd' => '1', 'idempotency_key' => (string) Str::uuid7(),
    ]));

    $this->withToken(tokenFor($a))->getJson('/internal/v1/runs')->assertOk()->assertJsonCount(0, 'data');
    $this->withToken(tokenFor(null, role: 'director'))->getJson('/internal/v1/runs')->assertOk()->assertJsonCount(1, 'data');
    expect(app(DatabaseScope::class)->runAsClient(ClientId::fromString($a->id), fn () => DB::select('select id from workflow_runs')))->toBe([]);
});

it('ties a step to its run client', function (): void {
    $a = makeClient('Client A');
    $b = makeClient('Client B');
    $run = makeRun($a);

    $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'research', 'role_key' => 'researcher', 'status' => 'queued']));
    expect(asOwner(fn () => $step->fresh()?->client_id))->toBe($a->id);

    expect(fn () => asOwner(fn () => DB::transaction(fn () => RunStep::query()->create([
        'run_id' => $run->id, 'client_id' => $b->id, 'key' => 'other', 'role_key' => 'researcher', 'status' => 'queued',
    ]))))->toThrow(QueryException::class, 'does not match');
});
