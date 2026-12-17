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
        Schema::create('consultations', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('run_id')->constrained('workflow_runs');
            $t->foreignUuid('asking_step_id')->constrained('run_steps');
            $t->uuid('consulted_step_id')->nullable()->unique();
            $t->string('from_role', 64);
            $t->string('to_role', 64);
            $t->text('question');
            $t->jsonb('context_refs')->default('[]');
            $t->text('answer')->nullable();
            $t->jsonb('answer_detail')->nullable();
            $t->decimal('cost_usd', 12, 6)->default(0);
            $t->string('status', 16)->default('requested');
            $t->char('idempotency_key', 64)->unique();
            $t->char('request_hash', 64);
            $t->timestampTz('answered_at', 6)->nullable();
            $t->timestampsTz(6);
            $t->index(['asking_step_id']);
            $t->index(['client_id', 'created_at']);
        });
        DB::statement("alter table consultations add constraint consultations_status check (status in ('requested', 'answered', 'failed'))");
        DB::statement("alter table consultations add constraint consultations_answer check (status <> 'answered' or answer is not null)");
        RowLevelSecurity::enable('consultations');
        DB::statement('revoke delete, truncate on consultations from orbit_app');

        Schema::table('run_steps', function (Blueprint $t): void {
            $t->uuid('consultation_id')->nullable();
            $t->string('parallel_group', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('run_steps', function (Blueprint $t): void {
            $t->dropColumn(['consultation_id', 'parallel_group']);
        });
        Schema::dropIfExists('consultations');
    }
};
