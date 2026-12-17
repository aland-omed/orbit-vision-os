<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', fn (Blueprint $t) => $t->timestampTz('profile_updated_at', 6)->nullable());
        Schema::create('client_facts', function (Blueprint $t): void {
            $this->versionColumns($t);
            $t->string('subject', 160);
            $t->string('attribute', 100);
            $t->jsonb('value');
            $t->string('locale', 8);
            $t->string('source_ref', 2000);
            $t->timestampTz('checked_at', 6);
            $t->timestampTz('valid_from', 6)->nullable();
            $t->timestampTz('valid_to', 6)->nullable();
            $t->string('status', 24)->default('suspected');
        });
        Schema::create('client_assets', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->string('storage_key', 255)->unique();
            $t->char('sha256', 64);
            $t->char('original_sha256', 64);
            $t->string('mime', 100);
            $t->unsignedInteger('width');
            $t->unsignedInteger('height');
            $t->unsignedBigInteger('byte_length');
            $t->string('provenance_note', 2000);
            $t->string('status', 24)->default('review_pending');
            $this->decisionColumns($t);
            $t->unique(['client_id', 'id']);
            $t->index(['client_id', 'created_at']);
        });
        Schema::create('brand_kits', function (Blueprint $t): void {
            $this->versionColumns($t);
            foreach (['colors', 'typography', 'restrictions', 'disclaimers', 'languages', 'logo_asset_ids'] as $field) {
                $t->jsonb($field);
            }
            $t->text('tone');
            $t->string('status', 24)->default('draft');
        });
        Schema::create('client_memory_requests', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained('clients');
            $t->char('key_hash', 64)->unique();
            $t->char('request_hash', 64);
            $t->jsonb('response');
            $t->timestampTz('created_at', 6);
            $t->index('client_id');
        });
        DB::statement('alter table client_facts add constraint client_facts_window check (valid_to is null or valid_from is null or valid_to > valid_from)');
        foreach (['client_facts', 'brand_kits'] as $table) {
            DB::statement("alter table {$table} add constraint {$table}_parent foreign key (client_id, parent_id) references {$table} (client_id, id)");
            DB::statement("alter table {$table} add constraint {$table}_version check (version >= 1)");
        }
        foreach (['client_facts' => 'suspected', 'client_assets' => 'review_pending', 'brand_kits' => 'draft'] as $table => $initial) {
            DB::statement("alter table {$table} add constraint {$table}_decision check ((status = '{$initial}' and approved_at is null and approved_by is null) or (status = 'approved' and approved_at is not null and approved_by is not null))");
        }
        DB::statement(<<<'SQL'
            create or replace function orbit_memory_immutable() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            begin
              if old.status = 'approved'
                or (to_jsonb(new) - array['status','approved_at','approved_by']) is distinct from
                   (to_jsonb(old) - array['status','approved_at','approved_by'])
                or new.status <> 'approved' then
                raise exception 'memory content is immutable; create a new version';
              end if;
              return new;
            end $$
            SQL);
        foreach (['client_facts', 'client_assets', 'brand_kits', 'client_memory_requests'] as $table) {
            RowLevelSecurity::enable($table);
            DB::statement("revoke delete, truncate on {$table} from orbit_app");
            if ($table === 'client_memory_requests') {
                DB::statement("revoke update on {$table} from orbit_app");
            } else {
                DB::statement("create trigger {$table}_immutable before update on {$table} for each row execute function orbit_memory_immutable()");
            }
        }
    }

    private function versionColumns(Blueprint $t): void
    {
        $t->uuid('id')->primary();
        $t->foreignUuid('client_id')->constrained('clients');
        $t->uuid('lineage_id');
        $t->unsignedInteger('version');
        $t->uuid('parent_id')->nullable();
        $this->decisionColumns($t);
        $t->unique(['client_id', 'id']);
        $t->unique(['lineage_id', 'version']);
        $t->index(['client_id', 'status', 'created_at']);
    }

    private function decisionColumns(Blueprint $t): void
    {
        $t->foreignUuid('created_by')->constrained('users');
        $t->foreignUuid('approved_by')->nullable()->constrained('users');
        $t->timestampTz('approved_at', 6)->nullable();
        $t->timestampTz('created_at', 6);
    }

    public function down(): void
    {
        foreach (['client_memory_requests', 'brand_kits', 'client_assets', 'client_facts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
