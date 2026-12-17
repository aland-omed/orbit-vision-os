<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->string('definition_key', 64);
            $table->integer('definition_version')->default(1);
            $table->string('status', 32);
            $table->jsonb('trigger')->default('{}');
            $table->decimal('budget_usd', 10, 4);
            $table->decimal('cost_usd', 10, 4)->default(0);
            $table->string('idempotency_key')->unique();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->index(['client_id', 'created_at']);
            $table->index('created_at');
        });
        RowLevelSecurity::enable('workflow_runs');

        Schema::create('run_steps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->string('key', 64);
            $table->string('role_key', 64);
            $table->string('status', 32);
            $table->integer('attempt')->default(1);
            $table->string('input_hash', 64)->nullable();
            $table->uuid('context_pack_id')->nullable();
            $table->jsonb('output')->nullable();
            $table->decimal('cost_usd', 10, 4)->default(0);
            $table->integer('turns')->default(0);
            $table->string('session_id')->nullable();
            $table->string('prompt_version', 64)->nullable();
            $table->timestampTz('heartbeat_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->jsonb('error')->nullable();
            $table->timestampsTz();
            $table->unique(['run_id', 'key', 'attempt']);
            $table->index(['status', 'heartbeat_at']);
            $table->index('client_id');
        });
        RowLevelSecurity::enable('run_steps');
        // A step always belongs to its run's client: copied on insert, a mismatch is rejected.
        DB::statement(<<<'SQL'
            create or replace function run_steps_inherit_client() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            declare run_client uuid;
            begin
              select client_id into run_client from public.workflow_runs where id = new.run_id;
              if new.client_id is null then
                new.client_id := run_client;
              elsif new.client_id is distinct from run_client then
                raise exception 'run_steps.client_id % does not match workflow_runs.client_id %', new.client_id, run_client;
              end if;
              return new;
            end $$
            SQL);
        DB::statement('create trigger run_steps_inherit_client before insert or update of client_id, run_id on run_steps for each row execute function run_steps_inherit_client()');

        // Ids only, no client content: no RLS.
        Schema::create('step_dependencies', function (Blueprint $table): void {
            $table->foreignUuid('step_id')->constrained('run_steps')->cascadeOnDelete();
            $table->foreignUuid('depends_on_step_id')->constrained('run_steps')->cascadeOnDelete();
            $table->primary(['step_id', 'depends_on_step_id']);
        });

        // Written by the agent service's SessionStore through the restricted orbit_sessions role.
        Schema::create('session_transcripts', function (Blueprint $table): void {
            $table->string('project_key');
            $table->string('session_id');
            $table->string('subpath')->default('');
            $table->integer('entry_index');
            $table->jsonb('entry');
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['project_key', 'session_id', 'subpath', 'entry_index']);
        });
        // Transcripts hold client conversation content and Director sessions span clients, so they
        // are isolated by grants rather than RLS: only the agent service's orbit_sessions role
        // can touch them; the Laravel runtime role orbit_app has no access (docs/DECISIONS.md).
        DB::statement('revoke all on session_transcripts from orbit_app');
        DB::statement('grant select, insert, update, delete on session_transcripts to orbit_sessions');

        Schema::create('schedule_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('schedule_key', 128);
            $table->timestampTz('occurrence_at');
            $table->string('status', 32);
            $table->string('idempotency_key')->unique();
            $table->timestampsTz();
            $table->index(['schedule_key', 'occurrence_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_runs');
        Schema::dropIfExists('session_transcripts');
        Schema::dropIfExists('step_dependencies');
        Schema::dropIfExists('run_steps');
        DB::statement('drop function if exists run_steps_inherit_client()');
        Schema::dropIfExists('workflow_runs');
    }
};
