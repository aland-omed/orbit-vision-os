<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Workflow engine v0 (p1.workflow_engine_v0): versioned definitions, context packs and handoffs,
 * plus status check constraints matching the state machine in docs/PROTOCOLS.md section 9.
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Agency configuration loaded from database/workflows/*.json; no client data, no RLS.
        Schema::create('workflow_definitions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('key', 64);
            $table->integer('version');
            $table->string('name');
            $table->jsonb('definition');
            $table->string('checksum', 64);
            $table->boolean('active')->default(true);
            $table->timestampsTz();
            $table->unique(['key', 'version']);
        });

        Schema::create('context_packs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('step_id')->unique()->constrained('run_steps')->cascadeOnDelete();
            $table->foreignUuid('run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->integer('version')->default(0);
            $table->jsonb('included_refs')->default('[]');
            $table->integer('token_estimate');
            $table->jsonb('content');
            $table->string('rendered_ref')->nullable();
            $table->timestampsTz();
            $table->index('client_id');
        });
        RowLevelSecurity::enable('context_packs');

        Schema::create('handoffs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->foreignUuid('from_step_id')->constrained('run_steps')->cascadeOnDelete();
            $table->foreignUuid('to_step_id')->constrained('run_steps')->cascadeOnDelete();
            $table->text('summary');
            $table->jsonb('artifact_ids')->default('[]');
            $table->timestampsTz();
            $table->unique(['from_step_id', 'to_step_id']);
            $table->index('to_step_id');
            $table->index('client_id');
        });
        RowLevelSecurity::enable('handoffs');

        // Packs and handoffs always carry their step's client, like run_steps carries its run's.
        DB::statement(<<<'SQL'
            create or replace function orbit_inherit_step_client() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            declare step_client uuid;
            declare step_run uuid;
            begin
              select client_id, run_id into step_client, step_run from public.run_steps
                where id = case when tg_table_name = 'handoffs' then new.from_step_id else new.step_id end;
              if new.run_id is distinct from step_run then
                raise exception '%.run_id % does not match the step''s run %', tg_table_name, new.run_id, step_run;
              end if;
              if new.client_id is null then
                new.client_id := step_client;
              elsif new.client_id is distinct from step_client then
                raise exception '%.client_id % does not match the step''s client %', tg_table_name, new.client_id, step_client;
              end if;
              return new;
            end $$
            SQL);
        DB::statement('create trigger context_packs_inherit_client before insert or update on context_packs for each row execute function orbit_inherit_step_client()');
        DB::statement('create trigger handoffs_inherit_client before insert or update on handoffs for each row execute function orbit_inherit_step_client()');

        DB::statement("alter table run_steps add constraint run_steps_status_check check (status in ('pending', 'queued', 'running', 'blocked', 'completed', 'failed', 'interrupted', 'cancelled'))");
        DB::statement("alter table workflow_runs add constraint workflow_runs_status_check check (status in ('queued', 'running', 'blocked', 'awaiting_approval', 'completed', 'cancelled'))");
        // The dispatcher's scans: ready steps oldest first.
        DB::statement("create index run_steps_dispatch_index on run_steps (created_at) where status in ('pending', 'queued')");
    }

    public function down(): void
    {
        DB::statement('drop index if exists run_steps_dispatch_index');
        DB::statement('alter table workflow_runs drop constraint if exists workflow_runs_status_check');
        DB::statement('alter table run_steps drop constraint if exists run_steps_status_check');
        Schema::dropIfExists('handoffs');
        Schema::dropIfExists('context_packs');
        DB::statement('drop function if exists orbit_inherit_step_client()');
        Schema::dropIfExists('workflow_definitions');
    }
};
