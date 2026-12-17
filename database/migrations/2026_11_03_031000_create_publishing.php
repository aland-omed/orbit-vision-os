<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p6.publishing. Additive: standing policies, external-action approvals and publications. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policies', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->nullable()->constrained('clients');
            $t->string('action', 24);
            $t->string('mode', 16);
            $t->jsonb('ceiling');
            $t->boolean('active')->default(true);
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz(6);
            $t->index(['client_id', 'action', 'active']);
        });
        DB::statement("alter table policies add constraint policies_action check (action in ('publish', 'ad_change'))");
        DB::statement("alter table policies add constraint policies_mode check (mode in ('per_action', 'standing'))");
        DB::statement("alter table policies add constraint policies_ceiling check (jsonb_typeof(ceiling) = 'object' and (mode = 'per_action' or ceiling <> '{}'::jsonb))");
        RowLevelSecurity::enable('policies', sharesAgencyRows: true);
        DB::statement('revoke delete, truncate on policies from orbit_app');

        Schema::create('external_approvals', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('kind', 16);
            $t->string('subject_type', 24);
            $t->uuid('subject_id');
            $t->string('status', 16)->default('pending');
            $t->jsonb('ceiling')->nullable();
            $t->foreignUuid('requested_by')->nullable()->constrained('users');
            $t->foreignUuid('decided_by')->nullable()->constrained('users');
            $t->timestampTz('decided_at', 6)->nullable();
            $t->text('note')->nullable();
            $t->timestampsTz(6);
            $t->unique(['subject_type', 'subject_id']);
            $t->index(['client_id', 'status']);
        });
        DB::statement("alter table external_approvals add constraint external_approvals_kind check (kind in ('publish', 'ad_change', 'report'))");
        DB::statement("alter table external_approvals add constraint external_approvals_subject check (subject_type in ('publication', 'ad_change', 'report'))");
        DB::statement("alter table external_approvals add constraint external_approvals_status check (status in ('pending', 'approved', 'rejected'))");
        DB::statement("alter table external_approvals add constraint external_approvals_decided check ((status = 'pending') = (decided_at is null))");
        DB::statement(<<<'SQL'
            create or replace function orbit_external_approvals_decide_once() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            begin
              if old.status <> 'pending' then
                raise exception 'external approval % is decided and never changes again', old.id;
              end if;
              if new.id is distinct from old.id or new.client_id is distinct from old.client_id or new.kind is distinct from old.kind
                 or new.subject_type is distinct from old.subject_type or new.subject_id is distinct from old.subject_id then
                raise exception 'external approval % identity is immutable', old.id;
              end if;
              return new;
            end $$
        SQL);
        DB::statement('create trigger external_approvals_decide_once before update on external_approvals for each row execute function orbit_external_approvals_decide_once()');
        RowLevelSecurity::enable('external_approvals');
        DB::statement('revoke delete, truncate on external_approvals from orbit_app');

        Schema::create('publications', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('artifact_id')->constrained('artifacts');
            $t->foreignUuid('work_item_id')->nullable()->constrained('work_items');
            $t->foreignUuid('account_id')->constrained('connected_accounts');
            $t->string('platform', 24);
            $t->string('format', 16);
            $t->text('caption');
            $t->jsonb('media')->default('[]');
            $t->timestampTz('scheduled_for', 6);
            $t->string('status', 20);
            $t->foreignUuid('approval_id')->nullable()->constrained('external_approvals');
            $t->foreignUuid('policy_id')->nullable()->constrained('policies');
            $t->char('idempotency_key', 64)->unique();
            $t->string('container_id', 128)->nullable();
            $t->string('external_post_id', 128)->nullable();
            $t->jsonb('would_send')->nullable();
            $t->string('mode', 8)->nullable();
            $t->string('mode_reason', 24)->nullable();
            $t->text('last_error')->nullable();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestampTz('published_at', 6)->nullable();
            $t->string('created_by', 64);
            $t->timestampsTz(6);
            $t->unique(['artifact_id', 'platform']);
            $t->index(['status', 'scheduled_for']);
            $t->index(['client_id', 'scheduled_for']);
        });
        DB::statement("alter table publications add constraint publications_status check (status in ('pending_approval', 'scheduled', 'publishing', 'published', 'failed', 'blocked', 'test_recorded', 'cancelled'))");
        DB::statement("alter table publications add constraint publications_mode check (mode is null or mode in ('live', 'test'))");
        // A publication that claims success has a live mode, a platform id and a time; a test mode row can never be published.
        DB::statement("alter table publications add constraint publications_published_is_live check (status <> 'published' or (mode = 'live' and external_post_id is not null and published_at is not null))");
        DB::statement("alter table publications add constraint publications_test_recorded check (status <> 'test_recorded' or (mode = 'test' and would_send is not null and published_at is null and external_post_id is null))");
        DB::statement("alter table publications add constraint publications_gate check (status in ('pending_approval', 'cancelled', 'failed', 'blocked') or approval_id is not null or policy_id is not null)");
        RowLevelSecurity::enable('publications');
        DB::statement('revoke delete, truncate on publications from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('publications');
        Schema::dropIfExists('external_approvals');
        DB::statement('drop function if exists orbit_external_approvals_decide_once()');
        Schema::dropIfExists('policies');
    }
};
