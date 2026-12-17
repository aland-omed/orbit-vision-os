<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p3.designer. Additive. `design_specs` (the validated projection of a `design_spec` artifact), `render_jobs`
 * (one row per render call and locale, failures included), `export_sets` (the downloadable set of an approved
 * graphic per platform spec) and `image_reservations` (an image authorization reserves its estimate atomically,
 * so parallel calls cannot overshoot a budget). Rendered outputs are `client_assets` rows (`rendered_graphic`,
 * `render_preview`), which have no human creator, so the creator check is widened. The first three tables are
 * append-only for the application role.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table client_assets drop constraint client_assets_creator');
        DB::statement("alter table client_assets add constraint client_assets_creator check (created_by is not null or kind in ('generated_image', 'rendered_graphic', 'render_preview'))");

        Schema::create('design_specs', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('run_id')->constrained('workflow_runs');
            $t->foreignUuid('step_id')->constrained('run_steps');
            $t->foreignUuid('artifact_id')->unique()->constrained('artifacts');
            $t->foreignUuid('template_id')->constrained('templates');
            $t->foreignUuid('template_version_id')->constrained('template_versions');
            $t->string('template_key', 64);
            $t->char('template_commit', 40);
            $t->string('brief', 1000);
            $t->jsonb('locales');
            $t->jsonb('sizes');
            $t->jsonb('slots');
            $t->jsonb('colors')->nullable();
            $t->jsonb('layout')->nullable();
            $t->jsonb('assets');
            $t->jsonb('imagery');
            $t->uuid('copy_ref')->nullable();
            $t->timestampTz('created_at', 6);
            $t->index(['client_id', 'created_at']);
            $t->index('run_id');
        });
        RowLevelSecurity::enable('design_specs');
        DB::statement('revoke update, delete, truncate on design_specs from orbit_app');

        Schema::create('render_jobs', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('run_id')->constrained('workflow_runs');
            $t->foreignUuid('step_id')->constrained('run_steps');
            $t->foreignUuid('design_spec_id')->constrained('design_specs');
            $t->string('mode', 8);
            $t->string('locale', 3);
            $t->string('status', 10);
            $t->char('template_commit', 40);
            $t->jsonb('outputs');
            $t->jsonb('a11y_text');
            $t->jsonb('warnings');
            $t->jsonb('assets_bound');
            $t->string('error_code', 40)->nullable();
            $t->string('error_message', 500)->nullable();
            $t->unsignedInteger('duration_ms');
            $t->string('idempotency_key', 255)->unique();
            $t->char('request_hash', 64);
            $t->timestampTz('created_at', 6);
            $t->index(['design_spec_id', 'created_at']);
            $t->index(['client_id', 'created_at']);
        });
        DB::statement("alter table render_jobs add constraint render_jobs_mode check (mode in ('compose', 'preview'))");
        DB::statement("alter table render_jobs add constraint render_jobs_locale check (locale in ('ckb', 'ar', 'en'))");
        DB::statement("alter table render_jobs add constraint render_jobs_status check ((status = 'succeeded' and error_code is null) or (status = 'failed' and error_code is not null))");
        RowLevelSecurity::enable('render_jobs');
        DB::statement('revoke update, delete, truncate on render_jobs from orbit_app');

        Schema::create('export_sets', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('run_id')->constrained('workflow_runs');
            $t->foreignUuid('artifact_id')->constrained('artifacts');
            $t->string('platform_spec', 40);
            $t->jsonb('items');
            $t->jsonb('missing');
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('created_at', 6);
            $t->unique(['artifact_id', 'platform_spec']);
            $t->index(['client_id', 'created_at']);
        });
        RowLevelSecurity::enable('export_sets');
        DB::statement('revoke update, delete, truncate on export_sets from orbit_app');

        Schema::create('image_reservations', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('run_id')->constrained('workflow_runs');
            $t->foreignUuid('step_id')->constrained('run_steps');
            $t->string('idempotency_key', 255)->unique();
            $t->decimal('estimate_usd', 12, 6);
            $t->string('status', 10)->default('reserved');
            $t->timestampTz('expires_at', 6);
            $t->timestampTz('created_at', 6);
            $t->timestampTz('settled_at', 6)->nullable();
            $t->index(['step_id', 'status']);
            $t->index(['run_id', 'status']);
        });
        DB::statement("alter table image_reservations add constraint image_reservations_status check (status in ('reserved', 'settled', 'released'))");
        DB::statement('alter table image_reservations add constraint image_reservations_estimate check (estimate_usd >= 0)');
        RowLevelSecurity::enable('image_reservations');
        DB::statement('revoke delete, truncate on image_reservations from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('image_reservations');
        Schema::dropIfExists('export_sets');
        Schema::dropIfExists('render_jobs');
        Schema::dropIfExists('design_specs');
        DB::statement('alter table client_assets drop constraint client_assets_creator');
        DB::statement("alter table client_assets add constraint client_assets_creator check (created_by is not null or kind = 'generated_image')");
    }
};
