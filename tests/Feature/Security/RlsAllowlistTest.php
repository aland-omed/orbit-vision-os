<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * p8.security L3. Any table with a `client_id` column must have forced row-level security and a read policy, with no
 * allowlist: a new client table without RLS fails here. Tables without `client_id` that are deliberately outside RLS
 * are listed with the reason, and each is documented in docs/SCHEMA.md.
 */
const NO_RLS_BY_DESIGN = [
    // Not client data.
    'availability', 'cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'password_reset_tokens', 'platform_apps',
    'role_prompt_versions', 'roles', 'schedule_runs', 'sessions', 'system_flags', 'users', 'workflow_definitions', 'cost_reconciliations',
    // Documented exceptions (docs/SCHEMA.md, "Tables outside row-level security").
    'eval_runs', 'research_tasks', 'step_dependencies', 'research_cache', 'session_transcripts',
];

it('forces RLS with a read policy on every table that has a client_id column', function (): void {
    $rows = DB::select(<<<'SQL'
        select c.relname, c.relrowsecurity, c.relforcerowsecurity,
               (select count(*) from pg_policies p where p.tablename = c.relname and p.cmd in ('SELECT', 'ALL')) as read_policies
        from information_schema.columns col
        join pg_class c on c.relname = col.table_name and c.relkind = 'r'
        join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
        where col.table_schema = 'public' and col.column_name = 'client_id'
        SQL);
    expect(count($rows))->toBeGreaterThan(50);
    foreach ($rows as $row) {
        expect($row->relrowsecurity)->toBeTrue("{$row->relname}: RLS not enabled")
            ->and($row->relforcerowsecurity)->toBeTrue("{$row->relname}: RLS not forced")
            ->and((int) $row->read_policies)->toBeGreaterThan(0, "{$row->relname}: no read policy");
    }
});

it('lists every table outside RLS that has no client_id, so a new one must be decided', function (): void {
    $rows = DB::select(<<<'SQL'
        select c.relname
        from pg_class c
        join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
        where c.relkind = 'r' and not c.relrowsecurity
          and not exists (select 1 from information_schema.columns col where col.table_schema = 'public' and col.table_name = c.relname and col.column_name = 'client_id')
        SQL);
    $unlisted = collect($rows)->pluck('relname')->reject(fn (string $t): bool => in_array($t, NO_RLS_BY_DESIGN, true))->values()->all();
    expect($unlisted)->toBe([], 'a table outside RLS must be added to NO_RLS_BY_DESIGN and docs/SCHEMA.md with its reason');
});

it('documents the three exceptions in docs/SCHEMA.md', function (): void {
    $schema = (string) file_get_contents(base_path('docs/SCHEMA.md'));
    foreach (['eval_runs', 'research_tasks', 'step_dependencies'] as $t) {
        expect($schema)->toContain($t);
    }
    expect($schema)->toContain('Tables outside row-level security');
});
