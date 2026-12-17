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
        Schema::create('workflow_continuations', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('approval_id')->constrained('approvals');
            $t->foreignUuid('run_id')->constrained('workflow_runs');
            $t->string('definition_key', 64);
            $t->string('item_key', 100);
            $t->jsonb('trigger');
            $t->string('idempotency_key', 255)->unique();
            $t->foreignUuid('target_run_id')->nullable()->constrained('workflow_runs');
            $t->string('status', 16)->default('pending');
            $t->unsignedInteger('attempts')->default(0);
            $t->string('last_error', 100)->nullable();
            $t->timestampTz('last_attempt_at')->nullable();
            $t->timestampsTz(6);
            $t->unique(['approval_id', 'item_key', 'definition_key'], 'workflow_continuations_source_unique');
            $t->index(['status', 'last_attempt_at']);
        });
        RowLevelSecurity::enable('workflow_continuations');
        DB::statement(<<<'SQL'
            create or replace function orbit_continuation_client_guard() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            begin
              if not exists (select 1 from approvals a where a.id = new.approval_id and a.run_id = new.run_id and a.client_id = new.client_id and a.status = 'approved') then
                raise exception 'continuation source does not match approved client run';
              end if;
              if new.target_run_id is not null and not exists (select 1 from workflow_runs r where r.id = new.target_run_id and r.client_id = new.client_id and r.definition_key = new.definition_key and r.idempotency_key = new.idempotency_key) then
                raise exception 'continuation target does not match client and key';
              end if;
              return new;
            end $$
            SQL);
        DB::statement('create trigger workflow_continuations_inherit_client before insert or update on workflow_continuations for each row execute function orbit_continuation_client_guard()');
        DB::statement("alter table workflow_continuations add constraint workflow_continuations_status check (status in ('pending', 'started'))");
    }

    public function down(): void
    {
        // Additive-only production migration; rollback intentionally preserves the durable outbox.
    }
};
