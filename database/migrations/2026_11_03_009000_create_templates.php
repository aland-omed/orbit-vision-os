<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p3.templates: `templates` and `template_versions`. Additive. Agency starter templates have a null
 * client_id and are visible to every scope (sharesAgencyRows); client templates are isolated by RLS.
 * Rows are never deleted: a version is the record that a commit was fixture-tested.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('templates', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->nullable()->constrained('clients');
            $t->string('key', 64);
            $t->string('name', 120);
            $t->string('kind', 24);
            $t->jsonb('schema');
            $t->jsonb('meta');
            $t->timestampsTz(6);
        });
        DB::statement("alter table templates add constraint templates_key_check check (key ~ '^[a-z0-9_]+\$')");
        DB::statement("alter table templates add constraint templates_kind_check check (kind in ('feed_post', 'carousel_cover', 'carousel_slide', 'story', 'reel_cover'))");
        DB::statement('create unique index templates_identity on templates (key, client_id) nulls not distinct');
        RowLevelSecurity::enable('templates', sharesAgencyRows: true);
        DB::statement('revoke delete, truncate on templates from orbit_app');

        Schema::create('template_versions', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('template_id')->constrained('templates');
            $t->foreignUuid('client_id')->nullable()->constrained('clients');
            $t->unsignedInteger('version');
            $t->char('commit_sha', 40);
            $t->string('source', 8);
            $t->string('fixture_status', 8)->default('pending');
            $t->unsignedSmallInteger('fixtures_passed')->default(0);
            $t->unsignedSmallInteger('fixtures_total')->default(0);
            $t->jsonb('fixture_report')->nullable();
            $t->timestampTz('fixture_ran_at', 6)->nullable();
            $t->foreignUuid('merged_by')->nullable()->constrained('users');
            $t->timestampTz('merged_at', 6)->nullable();
            $t->timestampTz('created_at', 6);
            $t->unique(['template_id', 'commit_sha']);
            $t->unique(['template_id', 'version']);
        });
        DB::statement("alter table template_versions add constraint template_versions_commit_check check (commit_sha ~ '^[0-9a-f]{40}\$')");
        DB::statement("alter table template_versions add constraint template_versions_source_check check (source in ('seed', 'codex'))");
        DB::statement("alter table template_versions add constraint template_versions_status_check check (fixture_status in ('pending', 'pass', 'fail', 'error'))");
        DB::statement("alter table template_versions add constraint template_versions_pass_check check (fixture_status <> 'pass' or (fixtures_total > 0 and fixtures_passed = fixtures_total))");
        RowLevelSecurity::enable('template_versions', sharesAgencyRows: true);
        DB::statement('revoke delete, truncate on template_versions from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('template_versions');
        Schema::dropIfExists('templates');
    }
};
