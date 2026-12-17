<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p3.codex_studio: `template_tasks` (Codex build/repair/variant/lint work on a branch of the templates
 * repository, pending a human merge) and `template_versions.task_id`. Additive. Like `templates`, a null
 * client_id is an agency task visible to every scope; a client task is isolated by RLS. Rows are never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('template_tasks', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->nullable()->constrained('clients');
            $t->foreignUuid('template_id')->nullable()->constrained('templates');
            $t->string('template_key', 64);
            $t->string('template_kind', 24);
            $t->string('kind', 8);
            $t->string('status', 12)->default('queued');
            $t->string('idempotency_key', 120)->unique();
            $t->char('request_hash', 64);
            $t->jsonb('spec');
            $t->string('screenshot_path', 300)->nullable();
            $t->char('base_commit', 40);
            $t->string('branch', 80);
            $t->char('head_commit', 40)->nullable();
            $t->foreignUuid('requested_by')->nullable()->constrained('users');
            $t->string('failure_code', 32)->nullable();
            $t->text('failure_detail')->nullable();
            $t->string('review_reason', 24)->nullable();
            $t->boolean('test_mode')->default(false);
            $t->string('model', 64)->nullable();
            $t->string('thread_id', 120)->nullable();
            $t->jsonb('output')->nullable();
            $t->jsonb('files_changed')->nullable();
            $t->text('diff')->nullable();
            $t->boolean('diff_truncated')->default(false);
            $t->jsonb('before_report')->nullable();
            $t->jsonb('after_report')->nullable();
            $t->jsonb('usage')->nullable();
            $t->decimal('usd_estimate', 12, 6)->nullable();
            $t->string('accounting_status', 16)->default('not_incurred');
            $t->foreignUuid('merged_version_id')->nullable()->constrained('template_versions');
            $t->foreignUuid('decided_by')->nullable()->constrained('users');
            $t->timestampTz('decided_at', 6)->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->timestampTz('started_at', 6)->nullable();
            $t->timestampTz('finished_at', 6)->nullable();
            $t->timestampsTz(6);
            $t->index(['status', 'created_at']);
        });
        DB::statement("alter table template_tasks add constraint template_tasks_key_check check (template_key ~ '^[a-z0-9_]{3,64}\$')");
        DB::statement("alter table template_tasks add constraint template_tasks_kind_check check (kind in ('build', 'repair', 'variant', 'lint'))");
        DB::statement("alter table template_tasks add constraint template_tasks_status_check check (status in ('queued', 'running', 'succeeded', 'failed', 'needs_review', 'merged', 'rejected'))");
        DB::statement("alter table template_tasks add constraint template_tasks_accounting_check check (accounting_status in ('not_incurred', 'unknown', 'estimated'))");
        DB::statement("alter table template_tasks add constraint template_tasks_failed_check check (status <> 'failed' or failure_code is not null)");
        DB::statement("alter table template_tasks add constraint template_tasks_merged_check check (status <> 'merged' or (merged_version_id is not null and decided_by is not null and head_commit is not null))");
        RowLevelSecurity::enable('template_tasks', sharesAgencyRows: true);
        DB::statement('revoke delete, truncate on template_tasks from orbit_app');

        Schema::table('template_versions', function (Blueprint $t): void {
            $t->foreignUuid('task_id')->nullable()->constrained('template_tasks');
        });
    }

    public function down(): void
    {
        Schema::table('template_versions', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('task_id');
        });
        Schema::dropIfExists('template_tasks');
    }
};
