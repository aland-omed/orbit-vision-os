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
        // Why a step stopped and what resolves it (docs/SCHEMA.md "Work graph").
        Schema::create('blockers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('step_id')->constrained('run_steps')->cascadeOnDelete();
            $table->foreignUuid('run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->string('reason_code', 64);
            $table->jsonb('detail')->default('{}');
            $table->string('resolution', 64)->nullable();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->index(['step_id', 'resolved_at']);
            $table->index(['client_id', 'created_at']);
        });
        DB::statement("alter table blockers add constraint blockers_reason_check check (reason_code in ('budget', 'policy', 'approval', 'invalid_output', 'recovery', 'human'))");
        RowLevelSecurity::enable('blockers');

        // Monthly AI spend ceiling per client; null uses config('orbit.budgets.client_monthly_usd').
        Schema::table('clients', function (Blueprint $table): void {
            $table->decimal('monthly_ai_budget_usd', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('monthly_ai_budget_usd'));
        Schema::dropIfExists('blockers');
    }
};
