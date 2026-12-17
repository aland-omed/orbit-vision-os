<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * p2.onboarding. Facts and brand kits proposed by a run remember which run and step proposed them,
 * and a person can now reject a proposal (with a reason) instead of leaving it suspected forever.
 * Additive columns; the decision check and the immutability trigger are replaced to allow the one
 * new transition suspected/draft -> rejected. Approved and rejected rows stay immutable, and no
 * policy or grant changes (RLS and the delete/truncate revocations from 003100 stay).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['client_facts', 'brand_kits'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->uuid('proposed_run_id')->nullable();
                $t->uuid('proposed_step_id')->nullable();
                $t->timestampTz('rejected_at', 6)->nullable();
                $t->foreignUuid('rejected_by')->nullable()->constrained('users');
                $t->string('rejection_reason', 500)->nullable();
            });
            DB::statement("create index {$table}_proposed_run on {$table} (client_id, proposed_run_id) where proposed_run_id is not null");
        }
        foreach (['client_facts' => 'suspected', 'brand_kits' => 'draft'] as $table => $initial) {
            DB::statement("alter table {$table} drop constraint {$table}_decision");
            DB::statement(<<<SQL
                alter table {$table} add constraint {$table}_decision check (
                  (status = '{$initial}' and approved_at is null and approved_by is null and rejected_at is null and rejected_by is null and rejection_reason is null)
                  or (status = 'approved' and approved_at is not null and approved_by is not null and rejected_at is null and rejected_by is null and rejection_reason is null)
                  or (status = 'rejected' and approved_at is null and approved_by is null and rejected_at is not null and rejected_by is not null and rejection_reason is not null))
                SQL);
        }
        DB::statement(<<<'SQL'
            create or replace function orbit_memory_immutable() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            begin
              if old.status in ('approved', 'rejected')
                or (to_jsonb(new) - array['status','approved_at','approved_by','rejected_at','rejected_by','rejection_reason']) is distinct from
                   (to_jsonb(old) - array['status','approved_at','approved_by','rejected_at','rejected_by','rejection_reason'])
                or new.status not in ('approved', 'rejected') then
                raise exception 'memory content is immutable; create a new version';
              end if;
              return new;
            end $$
            SQL);
    }

    public function down(): void
    {
        // Additive migration: nothing is dropped (docs/PRINCIPLES.md section 5).
    }
};
