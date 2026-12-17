<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** p4.client_approvals. Additive: `review_packs` and `review_pack_items` with forced RLS; a decided item never changes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_packs', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('title', 200);
            $t->string('status', 12)->default('draft');
            $t->foreignUuid('built_by')->constrained('users');
            $t->timestampTz('sent_at', 6)->nullable();
            $t->timestampsTz(6);
            $t->index(['client_id', 'status']);
        });
        DB::statement("alter table review_packs add constraint review_packs_status check (status in ('draft', 'sent', 'decided', 'withdrawn'))");
        RowLevelSecurity::enable('review_packs');
        DB::statement('revoke delete, truncate on review_packs from orbit_app');

        Schema::create('review_pack_items', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->foreignUuid('pack_id')->constrained('review_packs');
            $t->foreignUuid('artifact_id')->constrained('artifacts');
            $t->unsignedInteger('artifact_version');
            $t->string('status', 16)->default('pending');
            $t->string('reason_code', 32)->nullable();
            $t->text('note')->nullable();
            $t->foreignUuid('decided_by')->nullable()->constrained('users');
            $t->timestampTz('decided_at', 6)->nullable();
            $t->timestampsTz(6);
            $t->unique(['pack_id', 'artifact_id']);
        });
        DB::statement("alter table review_pack_items add constraint review_pack_items_status check (status in ('pending', 'approved', 'rejected', 'revise_requested'))");
        DB::statement("alter table review_pack_items add constraint review_pack_items_reason check (reason_code is null or reason_code in ('off_brief', 'wrong_angle', 'factually_wrong', 'weak_evidence', 'off_brand', 'wrong_timing', 'cultural_fit', 'not_needed', 'other'))");
        DB::statement("alter table review_pack_items add constraint review_pack_items_decision check ((status = 'pending' and decided_at is null and decided_by is null) or (status = 'approved' and decided_at is not null and decided_by is not null) or (status in ('rejected', 'revise_requested') and decided_at is not null and decided_by is not null and reason_code is not null and note is not null))");
        DB::statement(<<<'SQL'
            create or replace function orbit_review_item_immutable() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            begin
              if old.status <> 'pending' then
                raise exception 'a decided review item never changes';
              end if;
              return new;
            end $$
            SQL);
        DB::statement('create trigger review_pack_items_immutable before update on review_pack_items for each row execute function orbit_review_item_immutable()');
        RowLevelSecurity::enable('review_pack_items');
        DB::statement('revoke delete, truncate on review_pack_items from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('review_pack_items');
        Schema::dropIfExists('review_packs');
    }
};
