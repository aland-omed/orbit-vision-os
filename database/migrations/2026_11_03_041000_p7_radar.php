<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p7.radar: human research tasks (sector level, no client data), opportunities (client scoped, sourced),
 * weekly digests, and the shared public-page cache (p7.cost_opt uses it). Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('research_tasks', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('sector', 64);
            $t->string('title', 200);
            $t->text('instructions');
            $t->foreignUuid('assignee_user_id')->nullable()->constrained('users');
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('due_at', 6);
            $t->string('iso_week', 8);
            $t->string('status', 12)->default('open');
            $t->jsonb('capture')->nullable();
            $t->timestampTz('captured_at', 6)->nullable();
            $t->timestampTz('closed_at', 6)->nullable();
            $t->timestampsTz(6);
            $t->index(['sector', 'status']);
        });
        DB::statement("alter table research_tasks add constraint research_tasks_status check (status in ('open', 'captured', 'closed'))");
        DB::statement("alter table research_tasks add constraint research_tasks_capture check ((status = 'open' and capture is null) or (status <> 'open' and capture is not null and captured_at is not null))");

        Schema::create('opportunities', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('kind', 16);
            $t->foreignUuid('occasion_id')->nullable()->constrained('occasions');
            $t->foreignUuid('research_task_id')->nullable()->constrained('research_tasks');
            $t->foreignUuid('run_id')->nullable()->constrained('workflow_runs');
            $t->string('title', 300);
            $t->text('summary');
            $t->jsonb('evidence');
            $t->jsonb('scores');
            $t->jsonb('classification')->nullable();
            $t->decimal('total_score', 5, 2);
            $t->string('status', 12)->default('new');
            $t->unsignedSmallInteger('lead_time_days')->nullable();
            $t->string('iso_week', 8);
            $t->string('dedupe_key', 64);
            $t->text('decision_note')->nullable();
            $t->foreignUuid('decided_by')->nullable()->constrained('users');
            $t->timestampTz('decided_at', 6)->nullable();
            $t->timestampsTz(6);
            $t->unique(['client_id', 'dedupe_key']);
            $t->index(['client_id', 'iso_week', 'total_score']);
        });
        DB::statement("alter table opportunities add constraint opportunities_kind check (kind in ('occasion', 'news', 'human_capture', 'trend'))");
        DB::statement("alter table opportunities add constraint opportunities_status check (status in ('new', 'accepted', 'dismissed', 'expired'))");
        // Rule 6: an opportunity is a claim and carries at least one source.
        DB::statement("alter table opportunities add constraint opportunities_evidence check (jsonb_typeof(evidence) = 'array' and jsonb_array_length(evidence) >= 1)");
        DB::statement('alter table opportunities add constraint opportunities_score check (total_score between 0 and 100)');
        RowLevelSecurity::enable('opportunities');
        DB::statement('revoke delete, truncate on opportunities from orbit_app');

        Schema::create('radar_digests', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('iso_week', 8);
            $t->jsonb('items');
            $t->timestampTz('created_at', 6);
            $t->unique(['client_id', 'iso_week']);
        });
        RowLevelSecurity::enable('radar_digests');
        DB::statement('revoke update, delete, truncate on radar_digests from orbit_app');

        // Public pages only (the web domain policy), shared across clients: no client data, no client_id.
        Schema::create('research_cache', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->char('url_hash', 64)->unique();
            $t->string('url', 2048);
            $t->string('final_url', 2048);
            $t->string('host', 255);
            $t->timestampTz('fetched_at', 6);
            $t->timestampTz('expires_at', 6);
            $t->char('content_hash', 64);
            $t->unsignedInteger('byte_length');
            $t->string('trust_tier', 16);
            $t->string('content_ref', 1024);
            $t->timestampTz('created_at', 6);
            $t->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('research_cache');
        Schema::dropIfExists('radar_digests');
        Schema::dropIfExists('opportunities');
        Schema::dropIfExists('research_tasks');
    }
};
