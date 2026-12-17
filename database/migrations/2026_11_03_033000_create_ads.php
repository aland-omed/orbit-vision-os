<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p6.ads. Additive: ad accounts, campaign snapshots, authorized ceilings and proposed changes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_accounts', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('account_id')->constrained('connected_accounts');
            $t->string('platform', 16);
            $t->string('external_id', 64)->nullable();
            $t->string('name', 200);
            $t->char('currency', 3);
            $t->string('access_tier', 16)->default('read_only');
            $t->boolean('writes_enabled')->default(false);
            $t->timestampsTz(6);
            $t->index('client_id');
        });
        DB::statement("alter table ad_accounts add constraint ad_accounts_platform check (platform in ('google_ads', 'meta_ads'))");
        RowLevelSecurity::enable('ad_accounts');
        DB::statement('revoke delete, truncate on ad_accounts from orbit_app');

        Schema::create('ad_campaigns', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('ad_account_id')->constrained('ad_accounts');
            $t->string('external_id', 64);
            $t->string('name', 200);
            $t->string('status', 16);
            $t->decimal('daily_budget', 14, 2);
            $t->jsonb('metrics')->default('{}');
            $t->string('source', 20);
            $t->timestampTz('snapshot_at', 6);
            $t->timestampsTz(6);
            $t->unique(['ad_account_id', 'external_id']);
        });
        DB::statement("alter table ad_campaigns add constraint ad_campaigns_source check (source in ('live', 'recorded_fixture'))");
        DB::statement('alter table ad_campaigns add constraint ad_campaigns_budget check (daily_budget >= 0)');
        RowLevelSecurity::enable('ad_campaigns');
        DB::statement('revoke delete, truncate on ad_campaigns from orbit_app');

        Schema::create('ad_budgets', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('ad_account_id')->constrained('ad_accounts');
            $t->foreignUuid('campaign_id')->nullable()->constrained('ad_campaigns');
            $t->decimal('ceiling_amount', 14, 2);
            $t->char('currency', 3);
            $t->foreignUuid('set_by')->constrained('users');
            $t->timestampsTz(6);
        });
        DB::statement('alter table ad_budgets add constraint ad_budgets_positive check (ceiling_amount >= 0)');
        DB::statement('create unique index ad_budgets_scope on ad_budgets (ad_account_id, coalesce(campaign_id, \'00000000-0000-0000-0000-000000000000\'::uuid))');
        RowLevelSecurity::enable('ad_budgets');
        DB::statement('revoke delete, truncate on ad_budgets from orbit_app');

        Schema::create('ad_changes', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('ad_account_id')->constrained('ad_accounts');
            $t->foreignUuid('campaign_id')->constrained('ad_campaigns');
            $t->string('kind', 16);
            $t->jsonb('proposed');
            $t->text('reason');
            $t->string('status', 16);
            $t->foreignUuid('approval_id')->nullable()->constrained('external_approvals');
            $t->uuid('rolls_back_id')->nullable();
            $t->jsonb('apply_plan')->nullable();
            $t->jsonb('rollback')->nullable();
            $t->timestampTz('applied_at', 6)->nullable();
            $t->text('last_error')->nullable();
            $t->char('idempotency_key', 64)->unique();
            $t->string('proposed_by', 64);
            $t->timestampsTz(6);
            $t->index(['client_id', 'created_at']);
        });
        DB::statement('alter table ad_changes add constraint ad_changes_rolls_back foreign key (rolls_back_id) references ad_changes (id)');
        DB::statement("alter table ad_changes add constraint ad_changes_kind check (kind in ('budget_change', 'pause', 'resume'))");
        DB::statement("alter table ad_changes add constraint ad_changes_status check (status in ('proposed', 'approved', 'applied', 'test_recorded', 'rejected', 'failed', 'cancelled'))");
        DB::statement("alter table ad_changes add constraint ad_changes_applied check ((status = 'applied') = (applied_at is not null))");
        DB::statement("alter table ad_changes add constraint ad_changes_approval check (status = 'proposed' or status = 'cancelled' or approval_id is not null)");
        RowLevelSecurity::enable('ad_changes');
        DB::statement('revoke delete, truncate on ad_changes from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_changes');
        Schema::dropIfExists('ad_budgets');
        Schema::dropIfExists('ad_campaigns');
        Schema::dropIfExists('ad_accounts');
    }
};
