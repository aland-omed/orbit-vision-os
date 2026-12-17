<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p1.approval (docs/PROTOCOLS.md section 7): one row per owed approval, created pending when a
 * gated step completes, decided once. Additive: a new table and a nullable run column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table): void {
            // How an approval-gated run ended; null for runs without a decision.
            $table->string('outcome', 16)->nullable();
        });
        DB::statement("alter table workflow_runs add constraint workflow_runs_outcome_check check (outcome is null or outcome in ('approved', 'rejected'))");

        Schema::create('approvals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->foreignUuid('run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->foreignUuid('step_id')->constrained('run_steps')->cascadeOnDelete();
            $table->string('step_key', 64);
            $table->string('subject_type', 32);
            $table->uuid('subject_id');
            $table->string('kind', 32);
            $table->unsignedSmallInteger('round')->default(0);
            $table->string('status', 24)->default('pending');
            $table->text('decision_note')->nullable();
            $table->string('reason_code', 32)->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at', 6)->nullable();
            // sha256 of `user:<id>:<Idempotency-Key>` and of the decision body (replay and conflict).
            $table->string('decision_key', 64)->nullable()->unique();
            $table->string('decision_hash', 64)->nullable();
            $table->jsonb('decision_result')->nullable();
            $table->timestampsTz(6);
            $table->index(['client_id', 'status']);
            $table->index(['run_id', 'step_key']);
        });
        DB::statement("alter table approvals add constraint approvals_status_check check (status in ('pending', 'approved', 'rejected', 'revise_requested', 'cancelled'))");
        DB::statement("alter table approvals add constraint approvals_subject_type_check check (subject_type in ('step_output'))");
        DB::statement("alter table approvals add constraint approvals_reason_code_check check (reason_code is null or reason_code in ('off_brief', 'wrong_angle', 'factually_wrong', 'weak_evidence', 'off_brand', 'wrong_timing', 'cultural_fit', 'not_needed', 'other'))");
        DB::statement("create unique index approvals_one_pending_per_step_kind on approvals (step_id, kind) where status = 'pending'");
        DB::statement("create index approvals_pending_created_index on approvals (created_at) where status = 'pending'");

        RowLevelSecurity::enable('approvals');
        // run_id and client_id must match the step's (the shared trigger reads `step_id`).
        DB::statement('create trigger approvals_inherit_client before insert or update on approvals for each row execute function orbit_inherit_step_client()');

        // Immutable once decided: a decision is written once, and the identifying columns never change.
        DB::statement(<<<'SQL'
            create or replace function orbit_approvals_decide_once() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            begin
              if old.status <> 'pending' then
                raise exception 'approval % is already %', old.id, old.status;
              end if;
              if new.id is distinct from old.id or new.run_id is distinct from old.run_id or new.step_id is distinct from old.step_id
                 or new.kind is distinct from old.kind or new.subject_type is distinct from old.subject_type
                 or new.subject_id is distinct from old.subject_id or new.round is distinct from old.round
                 or new.created_at is distinct from old.created_at then
                raise exception 'approval % identifying columns are immutable', old.id;
              end if;
              return new;
            end $$
            SQL);
        DB::statement('create trigger approvals_decide_once before update on approvals for each row execute function orbit_approvals_decide_once()');
        DB::statement('revoke delete, truncate on approvals from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('approvals');
        DB::statement('drop function if exists orbit_approvals_decide_once()');
        DB::statement('alter table workflow_runs drop constraint if exists workflow_runs_outcome_check');
        Schema::table('workflow_runs', fn (Blueprint $table) => $table->dropColumn('outcome'));
    }
};
