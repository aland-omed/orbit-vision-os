<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p4.dashboards. Additive: `assignment_messages`, `footage_assets`, `revision_requests`, all with forced RLS and the person's own rows. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assignment_messages', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('assignment_id')->constrained('production_assignments');
            $t->foreignUuid('author_user_id')->nullable()->constrained('users');
            $t->string('author_role', 32);
            $t->string('kind', 16);
            $t->text('body');
            $t->jsonb('grounded_on')->default('[]');
            $t->timestampTz('created_at', 6);
            $t->index(['assignment_id', 'created_at']);
        });
        DB::statement("alter table assignment_messages add constraint assignment_messages_kind check (kind in ('ask', 'answer', 'blocker', 'date_proposal', 'note'))");
        RowLevelSecurity::enableWithOwnRows('assignment_messages', 'exists (select 1 from production_assignments a where a.id = assignment_messages.assignment_id)');
        DB::statement('revoke update, delete, truncate on assignment_messages from orbit_app');

        Schema::create('footage_assets', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('assignment_id')->constrained('production_assignments');
            $t->string('storage_key', 255)->unique();
            $t->string('original_name', 255);
            $t->string('mime', 100);
            $t->unsignedBigInteger('byte_length');
            $t->char('sha256', 64);
            $t->string('status', 20);
            $t->unsignedBigInteger('duration_ms')->nullable();
            $t->jsonb('metadata')->default('{}');
            $t->jsonb('scene_tags')->default('[]');
            $t->string('thumbnail_key', 255)->nullable();
            $t->text('ingest_error')->nullable();
            $t->foreignUuid('uploaded_by')->constrained('users');
            $t->timestampsTz(6);
            $t->unique(['assignment_id', 'sha256']);
        });
        DB::statement("alter table footage_assets add constraint footage_assets_status check (status in ('ingested', 'ingest_failed', 'ingest_unavailable'))");
        RowLevelSecurity::enableWithOwnRows('footage_assets', 'exists (select 1 from production_assignments a where a.id = footage_assets.assignment_id or a.source_assignment_id = footage_assets.assignment_id)');
        DB::statement('revoke delete, truncate on footage_assets from orbit_app');

        Schema::create('revision_requests', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('from_user_id')->constrained('users');
            $t->string('target_role', 32);
            $t->string('subject_type', 24);
            $t->uuid('subject_id');
            $t->string('scene_ref', 80)->nullable();
            $t->text('message');
            $t->string('status', 12)->default('open');
            $t->jsonb('response')->default('{}');
            $t->foreignUuid('run_id')->nullable()->constrained('workflow_runs');
            $t->string('idempotency_key', 255);
            $t->timestampsTz(6);
            $t->unique(['from_user_id', 'idempotency_key']);
        });
        DB::statement("alter table revision_requests add constraint revision_requests_status check (status in ('open', 'routed', 'answered', 'closed'))");
        RowLevelSecurity::enableWithOwnRows('revision_requests', "from_user_id = nullif(current_setting('app.user_id', true), '')::uuid");
        DB::statement('revoke delete, truncate on revision_requests from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('revision_requests');
        Schema::dropIfExists('footage_assets');
        Schema::dropIfExists('assignment_messages');
    }
};
