<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p4.calendar. Additive: `work_items` and `work_item_dependencies`, both with forced row-level security. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_items', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('kind', 40);
            $t->string('stage', 16);
            $t->string('title', 200);
            $t->foreignUuid('contract_id')->nullable()->constrained('contracts');
            $t->foreignUuid('deliverable_id')->nullable()->constrained('contract_deliverables');
            $t->date('period_start')->nullable();
            $t->date('scheduled_on')->nullable();
            $t->string('status', 16);
            $t->text('notes')->nullable();
            $t->foreignUuid('source_artifact_id')->nullable()->constrained('artifacts');
            $t->unsignedSmallInteger('source_index')->nullable();
            $t->string('created_by', 64);
            $t->timestampsTz(6);
            $t->index(['client_id', 'scheduled_on']);
            $t->index(['client_id', 'deliverable_id', 'period_start']);
        });
        DB::statement("alter table work_items add constraint work_items_stage check (stage in ('shoot', 'edit', 'publish'))");
        DB::statement("alter table work_items add constraint work_items_status check (status in ('unscheduled', 'scheduled', 'in_progress', 'done', 'cancelled'))");
        DB::statement("alter table work_items add constraint work_items_kind check (kind ~ '^[a-z][a-z0-9_]{0,39}$')");
        DB::statement("alter table work_items add constraint work_items_date check ((status = 'scheduled' and scheduled_on is not null) or (status = 'unscheduled' and scheduled_on is null) or status in ('in_progress', 'done', 'cancelled'))");
        DB::statement('create unique index work_items_source on work_items (source_artifact_id, source_index, stage) where source_artifact_id is not null');
        RowLevelSecurity::enable('work_items');
        DB::statement('revoke delete, truncate on work_items from orbit_app');

        Schema::create('work_item_dependencies', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('item_id')->constrained('work_items');
            $t->foreignUuid('depends_on_id')->constrained('work_items');
            $t->timestampTz('created_at', 6);
            $t->unique(['item_id', 'depends_on_id']);
            $t->index('depends_on_id');
        });
        DB::statement('alter table work_item_dependencies add constraint work_item_dependencies_distinct check (item_id <> depends_on_id)');
        RowLevelSecurity::enable('work_item_dependencies');
        DB::statement('revoke update, delete, truncate on work_item_dependencies from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('work_item_dependencies');
        Schema::dropIfExists('work_items');
    }
};
