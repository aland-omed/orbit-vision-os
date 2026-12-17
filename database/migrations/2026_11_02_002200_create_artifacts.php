<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p1.roles_v0: `artifacts` v0, one row per version (docs/SCHEMA.md). Written by role steps through
 * `artifact_write`; content never changes; status follows the approval decision of the step's
 * gate; approved and rejected rows never change again. Additive: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('artifacts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('client_id')->constrained('clients');
            $table->foreignUuid('run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->foreignUuid('step_id')->constrained('run_steps')->cascadeOnDelete();
            $table->string('role_key', 64);
            $table->string('kind', 32);
            $table->string('title', 200);
            $table->string('status', 24)->default('draft');
            $table->jsonb('content');
            $table->char('content_hash', 64);
            $table->unsignedInteger('version');
            $table->uuid('lineage_id');
            $table->uuid('parent_id')->nullable();
            $table->timestampTz('submitted_at', 6)->nullable();
            $table->foreignUuid('approval_id')->nullable()->constrained('approvals');
            $table->timestampTz('decided_at', 6)->nullable();
            $table->char('idempotency_key', 64)->unique();
            $table->char('request_hash', 64);
            $table->timestampsTz(6);
            $table->unique(['lineage_id', 'version']);
            $table->index(['run_id', 'created_at']);
            $table->index(['client_id', 'kind', 'created_at']);
            $table->index('approval_id');
            $table->index('step_id');
        });
        DB::statement('alter table artifacts add constraint artifacts_parent_id_foreign foreign key (parent_id) references artifacts (id)');
        DB::statement("alter table artifacts add constraint artifacts_kind_check check (kind in ('research_memo', 'strategy', 'concept', 'script', 'storyboard', 'copy', 'design_spec', 'graphic', 'carousel', 'report', 'production_brief'))");
        DB::statement("alter table artifacts add constraint artifacts_status_check check (status in ('draft', 'pending_approval', 'approved', 'rejected'))");
        DB::statement("alter table artifacts add constraint artifacts_content_check check (jsonb_typeof(content) = 'object' and version >= 1)");
        DB::statement("alter table artifacts add constraint artifacts_approval_check check (status = 'draft' or approval_id is not null)");

        RowLevelSecurity::enable('artifacts');
        DB::statement('create trigger artifacts_inherit_client before insert or update on artifacts for each row execute function orbit_inherit_step_client()');

        DB::statement(<<<'SQL'
            create or replace function orbit_artifacts_guard() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            begin
              if old.status in ('approved', 'rejected') then
                raise exception 'artifact % is % and never changes again', old.id, old.status;
              end if;
              if new.id is distinct from old.id or new.client_id is distinct from old.client_id
                 or new.run_id is distinct from old.run_id or new.step_id is distinct from old.step_id
                 or new.role_key is distinct from old.role_key or new.kind is distinct from old.kind
                 or new.title is distinct from old.title or new.content is distinct from old.content
                 or new.content_hash is distinct from old.content_hash or new.version is distinct from old.version
                 or new.lineage_id is distinct from old.lineage_id or new.parent_id is distinct from old.parent_id
                 or new.idempotency_key is distinct from old.idempotency_key or new.request_hash is distinct from old.request_hash
                 or new.created_at is distinct from old.created_at then
                raise exception 'artifact % content and identity are immutable; write a new version', old.id;
              end if;
              if new.approval_id is distinct from old.approval_id and not (old.status = 'draft' and new.status = 'pending_approval') then
                raise exception 'artifact % gets its approval only when it goes under one', old.id;
              end if;
              if new.submitted_at is distinct from old.submitted_at and old.status <> 'draft' then
                raise exception 'artifact % can be submitted only while draft', old.id;
              end if;
              if new.status is distinct from old.status and not (
                   (old.status = 'draft' and new.status = 'pending_approval')
                or (old.status = 'pending_approval' and new.status in ('approved', 'rejected', 'draft'))
              ) then
                raise exception 'artifact % cannot move from % to %', old.id, old.status, new.status;
              end if;
              return new;
            end $$
            SQL);
        DB::statement('create trigger artifacts_guard before update on artifacts for each row execute function orbit_artifacts_guard()');
        DB::statement('revoke delete, truncate on artifacts from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('artifacts');
        DB::statement('drop function if exists orbit_artifacts_guard()');
    }
};
