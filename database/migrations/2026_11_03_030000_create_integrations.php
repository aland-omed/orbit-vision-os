<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p6.integrations. Additive: platform app state (agency wide), connected accounts and OAuth states. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_apps', function (Blueprint $t): void {
            $t->string('app_key', 24)->primary();
            $t->string('app_id', 128)->nullable();
            $t->string('review_status', 16)->default('not_created');
            $t->boolean('audit_passed')->default(false);
            $t->foreignUuid('updated_by')->nullable()->constrained('users');
            $t->timestampsTz(6);
        });
        DB::statement("alter table platform_apps add constraint platform_apps_key check (app_key in ('meta', 'tiktok', 'youtube', 'google_ads'))");
        DB::statement("alter table platform_apps add constraint platform_apps_status check (review_status in ('not_created', 'not_submitted', 'in_review', 'approved', 'rejected'))");
        DB::statement('revoke delete, truncate on platform_apps from orbit_app');

        Schema::create('connected_accounts', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('platform', 24);
            $t->string('external_id', 128)->nullable();
            $t->string('display_name', 200);
            $t->text('token_ciphertext')->nullable();
            $t->text('refresh_token_ciphertext')->nullable();
            $t->jsonb('scopes')->default('[]');
            $t->timestampTz('token_expires_at', 6)->nullable();
            $t->boolean('test_mode')->default(true);
            $t->string('status', 16)->default('connected');
            $t->timestampTz('connected_at', 6)->nullable();
            $t->timestampTz('disconnected_at', 6)->nullable();
            $t->timestampsTz(6);
            $t->index(['client_id', 'platform']);
        });
        DB::statement("alter table connected_accounts add constraint connected_accounts_platform check (platform in ('instagram', 'facebook_page', 'tiktok', 'youtube', 'google_ads', 'meta_ads'))");
        DB::statement("alter table connected_accounts add constraint connected_accounts_status check (status in ('connected', 'disconnected'))");
        // A test account never holds a token; a live-capable account may.
        DB::statement('alter table connected_accounts add constraint connected_accounts_test_no_token check (not test_mode or (token_ciphertext is null and refresh_token_ciphertext is null))');
        RowLevelSecurity::enable('connected_accounts');
        DB::statement('revoke delete, truncate on connected_accounts from orbit_app');

        Schema::create('oauth_states', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('platform', 24);
            $t->char('state_hash', 64)->unique();
            $t->foreignUuid('user_id')->constrained('users');
            $t->timestampTz('expires_at', 6);
            $t->timestampTz('used_at', 6)->nullable();
            $t->timestampTz('created_at', 6);
        });
        RowLevelSecurity::enable('oauth_states');
        DB::statement('revoke delete, truncate on oauth_states from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_states');
        Schema::dropIfExists('connected_accounts');
        Schema::dropIfExists('platform_apps');
    }
};
