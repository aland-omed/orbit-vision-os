<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p2.creative_roles: the `script_package` artifact kind, `concept` vectors in `embeddings` (the
 * originality archive), and `originality_checks` (what the platform measured, kept apart from
 * anything a model writes). Additive: two check constraints are widened, one table is new.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table artifacts drop constraint artifacts_kind_check');
        DB::statement("alter table artifacts add constraint artifacts_kind_check check (kind in ('research_memo', 'strategy', 'concept', 'script', 'storyboard', 'copy', 'design_spec', 'graphic', 'carousel', 'report', 'production_brief', 'script_package'))");
        DB::statement('alter table embeddings drop constraint embeddings_source');
        DB::statement("alter table embeddings add constraint embeddings_source check (source_type in ('fact', 'concept'))");

        Schema::create('originality_checks', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('run_id')->constrained('workflow_runs');
            $t->foreignUuid('step_id')->constrained('run_steps');
            $t->foreignUuid('artifact_id')->constrained('artifacts');
            $t->string('status', 16);
            $t->string('reason_code', 40)->nullable();
            $t->string('reason', 300)->nullable();
            $t->string('model', 80)->nullable();
            $t->unsignedSmallInteger('window_days');
            $t->unsignedInteger('compared_against')->default(0);
            $t->decimal('flag_threshold', 4, 3);
            $t->jsonb('results')->default('[]');
            $t->char('idempotency_key', 64)->unique();
            $t->char('request_hash', 64);
            $t->timestampTz('created_at', 6);
            $t->index(['artifact_id', 'created_at']);
            $t->index(['client_id', 'created_at']);
        });
        DB::statement("alter table originality_checks add constraint originality_checks_status check (status in ('scored', 'not_available'))");
        DB::statement("alter table originality_checks add constraint originality_checks_reason check ((status = 'scored' and reason_code is null) or (status = 'not_available' and reason_code is not null and reason is not null))");
        RowLevelSecurity::enable('originality_checks');
        DB::statement('revoke update, delete, truncate on originality_checks from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('originality_checks');
        DB::statement('alter table embeddings drop constraint embeddings_source');
        DB::statement("alter table embeddings add constraint embeddings_source check (source_type in ('fact'))");
        DB::statement('alter table artifacts drop constraint artifacts_kind_check');
        DB::statement("alter table artifacts add constraint artifacts_kind_check check (kind in ('research_memo', 'strategy', 'concept', 'script', 'storyboard', 'copy', 'design_spec', 'graphic', 'carousel', 'report', 'production_brief'))");
    }
};
