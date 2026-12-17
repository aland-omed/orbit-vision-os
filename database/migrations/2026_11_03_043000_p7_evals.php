<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p7.evals: dataset of archived decided work, runs per prompt version, per-case results. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('eval_cases', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('source_step_id')->unique()->constrained('run_steps');
            $t->foreignUuid('approval_id')->constrained('approvals');
            $t->string('role_key', 64);
            $t->string('definition_key', 64);
            $t->string('step_key', 64);
            $t->string('label', 12);
            $t->boolean('held_out');
            $t->jsonb('input');
            $t->jsonb('reference_output');
            $t->jsonb('output_schema')->nullable();
            $t->timestampTz('created_at', 6);
            $t->index(['role_key', 'held_out']);
        });
        DB::statement("alter table eval_cases add constraint eval_cases_label check (label in ('approved', 'rejected'))");
        RowLevelSecurity::enable('eval_cases');
        DB::statement('revoke update, delete, truncate on eval_cases from orbit_app');

        // Aggregates only: no client content.
        Schema::create('eval_runs', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('role_key', 64);
            $t->unsignedInteger('prompt_version');
            $t->string('executor', 12);
            $t->string('judge', 12);
            $t->string('status', 12);
            $t->unsignedInteger('cases_total');
            $t->unsignedInteger('schema_failures')->default(0);
            $t->decimal('mean_deterministic', 5, 2)->nullable();
            $t->decimal('mean_total', 5, 2)->nullable();
            $t->decimal('cost_usd', 10, 4)->default(0);
            $t->jsonb('report');
            $t->string('idempotency_key', 120)->unique();
            $t->foreignUuid('created_by')->nullable()->constrained('users');
            $t->timestampTz('started_at', 6);
            $t->timestampTz('completed_at', 6)->nullable();
            $t->index(['role_key', 'prompt_version']);
        });
        DB::statement("alter table eval_runs add constraint eval_runs_status check (status in ('completed', 'failed'))");
        DB::statement("alter table eval_runs add constraint eval_runs_executor check (executor in ('fake', 'agent'))");

        Schema::create('eval_results', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('eval_run_id')->constrained('eval_runs')->cascadeOnDelete();
            $t->foreignUuid('eval_case_id')->constrained('eval_cases');
            $t->foreignUuid('client_id')->constrained('clients');
            $t->boolean('schema_valid');
            $t->jsonb('checks');
            $t->decimal('deterministic_score', 5, 2);
            $t->jsonb('judgment')->nullable();
            $t->decimal('judgment_score', 5, 2)->nullable();
            $t->decimal('total_score', 5, 2);
            $t->unique(['eval_run_id', 'eval_case_id']);
        });
        RowLevelSecurity::enable('eval_results');
        DB::statement('revoke update, delete, truncate on eval_results from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('eval_results');
        Schema::dropIfExists('eval_runs');
        Schema::dropIfExists('eval_cases');
    }
};
