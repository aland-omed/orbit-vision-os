<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p1.roles_v0 (docs/AGENTS.md, docs/SCHEMA.md): persisted runtime roles and their versioned
 * system prompts. Agency configuration like `workflow_definitions`: no client data, no RLS.
 * A prompt version never changes once stored (active or retired); a new prompt is a new version.
 * Additive: two new tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->string('name', 120);
            $table->string('department', 120);
            $table->string('kind', 16);
            $table->string('default_model', 64)->nullable();
            $table->string('default_effort', 16)->nullable();
            $table->timestampsTz(6);
        });
        DB::statement("alter table roles add constraint roles_kind_check check (kind in ('claude', 'codex'))");
        DB::statement("alter table roles add constraint roles_key_check check (key ~ '^[a-z][a-z0-9_]{0,63}$')");

        Schema::create('role_prompt_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('role_key', 64);
            $table->foreign('role_key')->references('key')->on('roles');
            $table->unsignedInteger('version');
            $table->string('label', 80)->unique();
            $table->text('system_prompt');
            $table->jsonb('agents');
            $table->jsonb('tools');
            $table->string('checksum', 64);
            $table->string('status', 16);
            $table->timestampTz('activated_at', 6)->nullable();
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);
            $table->unique(['role_key', 'version']);
        });
        DB::statement("alter table role_prompt_versions add constraint role_prompt_versions_status_check check (status in ('active', 'retired'))");
        DB::statement("alter table role_prompt_versions add constraint role_prompt_versions_label_check check (label = role_key || '@' || version::text)");
        DB::statement("alter table role_prompt_versions add constraint role_prompt_versions_agents_check check (jsonb_typeof(agents) = 'object' and jsonb_typeof(tools) = 'array')");
        DB::statement("alter table role_prompt_versions add constraint role_prompt_versions_retired_check check ((status = 'retired') = (retired_at is not null))");
        DB::statement("create unique index role_prompt_versions_one_active on role_prompt_versions (role_key) where status = 'active'");

        // Immutable once stored: only active → retired, with its timestamp.
        DB::statement(<<<'SQL'
            create or replace function orbit_role_prompt_versions_immutable() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            begin
              if new.id is distinct from old.id or new.role_key is distinct from old.role_key
                 or new.version is distinct from old.version or new.label is distinct from old.label
                 or new.system_prompt is distinct from old.system_prompt or new.agents is distinct from old.agents
                 or new.tools is distinct from old.tools or new.checksum is distinct from old.checksum
                 or new.activated_at is distinct from old.activated_at or new.created_at is distinct from old.created_at then
                raise exception 'role prompt version % is immutable; add a new version', old.label;
              end if;
              if new.status is distinct from old.status and not (old.status = 'active' and new.status = 'retired') then
                raise exception 'role prompt version % cannot move from % to %', old.label, old.status, new.status;
              end if;
              if old.status = 'retired' and new.retired_at is distinct from old.retired_at then
                raise exception 'role prompt version % is retired', old.label;
              end if;
              return new;
            end $$
            SQL);
        DB::statement('create trigger role_prompt_versions_immutable before update on role_prompt_versions for each row execute function orbit_role_prompt_versions_immutable()');
        DB::statement('revoke delete, truncate on role_prompt_versions from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('role_prompt_versions');
        DB::statement('drop function if exists orbit_role_prompt_versions_immutable()');
        Schema::dropIfExists('roles');
    }
};
