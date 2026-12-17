<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p4.producer. Additive: blocker reason `capacity`, `availability`, `production_assignments` (forced RLS plus the assignee's own rows). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table blockers drop constraint blockers_reason_check');
        DB::statement("alter table blockers add constraint blockers_reason_check check (reason_code in ('budget', 'policy', 'approval', 'invalid_output', 'recovery', 'human', 'paused', 'capacity'))");

        Schema::create('availability', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained('users');
            $t->date('date');
            $t->decimal('hours', 4, 1);
            $t->string('note', 200)->nullable();
            $t->timestampsTz(6);
            $t->unique(['user_id', 'date']);
        });
        DB::statement('alter table availability add constraint availability_hours check (hours >= 0 and hours <= 24)');

        Schema::create('production_assignments', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('work_item_id')->constrained('work_items');
            $t->string('kind', 8);
            $t->foreignUuid('assignee_user_id')->constrained('users');
            $t->uuid('source_assignment_id')->nullable();
            $t->foreignUuid('brief_artifact_id')->nullable()->constrained('artifacts');
            $t->string('title', 200);
            $t->decimal('effort_hours', 5, 1);
            $t->date('scheduled_on');
            $t->date('due_on')->nullable();
            $t->string('status', 16)->default('assigned');
            $t->date('proposed_on')->nullable();
            $t->text('blocker_note')->nullable();
            $t->jsonb('shot_progress')->default('{}');
            $t->jsonb('workspace')->default('{}');
            $t->timestampTz('submitted_at', 6)->nullable();
            $t->string('created_by', 64);
            $t->timestampsTz(6);
            $t->index(['assignee_user_id', 'scheduled_on']);
            $t->index(['client_id', 'scheduled_on']);
        });
        DB::statement('alter table production_assignments add constraint production_assignments_source foreign key (source_assignment_id) references production_assignments (id)');
        DB::statement("alter table production_assignments add constraint production_assignments_kind check (kind in ('shoot', 'edit'))");
        DB::statement("alter table production_assignments add constraint production_assignments_status check (status in ('assigned', 'accepted', 'date_proposed', 'blocked', 'in_progress', 'submitted', 'done', 'cancelled'))");
        DB::statement('alter table production_assignments add constraint production_assignments_effort check (effort_hours > 0 and effort_hours <= 80)');
        DB::statement("create unique index production_assignments_live on production_assignments (work_item_id) where status <> 'cancelled'");
        RowLevelSecurity::enableWithOwnRows('production_assignments', "assignee_user_id = nullif(current_setting('app.user_id', true), '')::uuid");
        DB::statement('revoke delete, truncate on production_assignments from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('production_assignments');
        Schema::dropIfExists('availability');
    }
};
