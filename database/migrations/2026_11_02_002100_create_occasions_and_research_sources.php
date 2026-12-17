<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p1.roles_v0 (docs/SCHEMA.md "Intelligence", ADR 0008):
 * - `occasions`: the occasion registry. A row exists only with its source, check time and
 *   verifier; agency-wide rows (null client) are shared with every client scope.
 * - `research_sources`: one append-only row per recorded `web_fetch`, under the step's client.
 * Additive: two new tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('occasions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->string('tier', 16);
            $table->string('name', 200);
            $table->jsonb('date_rule');
            $table->boolean('requires_announcement');
            $table->string('source_url', 2048);
            $table->timestampTz('checked_at', 6);
            $table->string('verified_by', 200);
            $table->text('notes')->nullable();
            $table->timestampsTz(6);
            $table->index(['client_id', 'tier']);
        });
        DB::statement("alter table occasions add constraint occasions_tier_check check (tier in ('international', 'iraq', 'krg', 'religious', 'commercial', 'city', 'client'))");
        DB::statement("alter table occasions add constraint occasions_client_tier_check check ((tier = 'client') = (client_id is not null))");
        DB::statement("alter table occasions add constraint occasions_date_rule_check check (jsonb_typeof(date_rule) = 'object' and date_rule ->> 'kind' in ('fixed', 'dated', 'hijri'))");
        DB::statement("alter table occasions add constraint occasions_source_check check (source_url like 'https://%' and length(verified_by) > 0)");
        DB::statement('create unique index occasions_identity on occasions (tier, name, client_id) nulls not distinct');
        RowLevelSecurity::enable('occasions', sharesAgencyRows: true);

        Schema::create('research_sources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('client_id')->constrained('clients');
            $table->foreignUuid('run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->foreignUuid('step_id')->constrained('run_steps')->cascadeOnDelete();
            $table->string('url', 2048);
            $table->string('final_url', 2048);
            $table->string('host', 255);
            $table->timestampTz('fetched_at', 6);
            $table->unsignedSmallInteger('http_status');
            $table->string('content_type', 255)->nullable();
            $table->char('content_hash', 64);
            $table->unsignedInteger('byte_length');
            $table->boolean('truncated');
            $table->string('trust_tier', 16);
            $table->string('content_ref', 1024)->nullable();
            $table->char('idempotency_key', 64)->unique();
            $table->char('request_hash', 64);
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->index(['client_id', 'final_url', 'content_hash']);
            $table->index('step_id');
        });
        DB::statement("alter table research_sources add constraint research_sources_tier_check check (trust_tier in ('official', 'press', 'other'))");
        DB::statement("alter table research_sources add constraint research_sources_hash_check check (content_hash ~ '^[0-9a-f]{64}$')");
        RowLevelSecurity::enable('research_sources');
        DB::statement('create trigger research_sources_inherit_client before insert or update on research_sources for each row execute function orbit_inherit_step_client()');
        // Append-only: a recorded fetch is evidence (rule 6).
        DB::statement('revoke update, delete, truncate on research_sources from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('research_sources');
        Schema::dropIfExists('occasions');
    }
};
