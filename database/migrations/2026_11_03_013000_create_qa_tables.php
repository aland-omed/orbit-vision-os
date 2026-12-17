<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p3.qa. Additive. `qa_checks` (one row per deterministic check of one design spec version and one composition
 * basis; append-only, so a repeat returns the stored result), `qa_reviews` (the Reviewer's findings on a graphic,
 * stored next to the checks), licence columns on `client_assets` (set when the asset is created: memory rows are
 * immutable) and `design_specs.fact_ids` (the facts the copy relies on).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_assets', function (Blueprint $t): void {
            $t->string('license_type', 24)->nullable();
            $t->string('license_holder', 200)->nullable();
            $t->string('license_basis', 500)->nullable();
            $t->timestampTz('license_expires_at', 6)->nullable();
        });
        DB::statement("alter table client_assets add constraint client_assets_license_type check (license_type is null or license_type in ('owned', 'licensed', 'stock', 'client_supplied', 'ai_generated'))");

        Schema::table('design_specs', function (Blueprint $t): void {
            $t->jsonb('fact_ids')->default('[]');
        });

        Schema::create('qa_checks', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('run_id')->constrained('workflow_runs');
            $t->foreignUuid('artifact_version_id')->constrained('artifacts');
            $t->string('check_key', 16);
            $t->char('basis_hash', 64);
            $t->boolean('passed');
            $t->string('summary', 500);
            $t->jsonb('detail');
            $t->timestampTz('created_at', 6);
            $t->unique(['artifact_version_id', 'check_key', 'basis_hash']);
            $t->index(['client_id', 'created_at']);
            $t->index('run_id');
        });
        DB::statement("alter table qa_checks add constraint qa_checks_key check (check_key in ('logo', 'copy', 'color', 'safe_zone', 'dimensions', 'license', 'facts'))");
        RowLevelSecurity::enable('qa_checks');
        DB::statement('revoke update, delete, truncate on qa_checks from orbit_app');

        Schema::create('qa_reviews', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('run_id')->constrained('workflow_runs');
            $t->foreignUuid('step_id')->constrained('run_steps');
            $t->foreignUuid('artifact_version_id')->constrained('artifacts');
            $t->string('verdict', 8);
            $t->jsonb('findings');
            $t->jsonb('checks_run');
            $t->boolean('needs_native_review');
            $t->boolean('pixels_seen');
            $t->string('idempotency_key', 255)->unique();
            $t->char('request_hash', 64);
            $t->timestampTz('created_at', 6);
            $t->index(['artifact_version_id', 'created_at']);
            $t->index(['client_id', 'created_at']);
        });
        DB::statement("alter table qa_reviews add constraint qa_reviews_verdict check (verdict in ('pass', 'revise', 'block'))");
        RowLevelSecurity::enable('qa_reviews');
        DB::statement('revoke update, delete, truncate on qa_reviews from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('qa_reviews');
        Schema::dropIfExists('qa_checks');
        Schema::table('design_specs', fn (Blueprint $t) => $t->dropColumn('fact_ids'));
        DB::statement('alter table client_assets drop constraint client_assets_license_type');
        Schema::table('client_assets', fn (Blueprint $t) => $t->dropColumn(['license_type', 'license_holder', 'license_basis', 'license_expires_at']));
    }
};
