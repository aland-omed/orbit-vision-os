<?php

declare(strict_types=1);

use App\Modules\Shared\Infrastructure\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p7.occasions (docs/SCHEMA.md "Phase 7"): yearly verification tasks, recorded announcements and the
 * Phase 7 idempotent request log. Additive: three new tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Phase 7 write requests (occasions, research tasks, evals, lessons): one row per key.
        Schema::create('intel_requests', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->nullable()->constrained('clients');
            $t->char('key_hash', 64)->unique();
            $t->char('request_hash', 64);
            $t->jsonb('response');
            $t->timestampTz('created_at', 6);
        });
        RowLevelSecurity::enable('intel_requests');
        DB::statement('revoke update, delete, truncate on intel_requests from orbit_app');

        Schema::create('occasion_verifications', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('occasion_id')->constrained('occasions')->cascadeOnDelete();
            $t->foreignUuid('client_id')->nullable()->constrained('clients');
            $t->unsignedSmallInteger('due_year');
            $t->string('status', 12)->default('open');
            $t->timestampTz('opened_at', 6);
            $t->timestampTz('completed_at', 6)->nullable();
            $t->string('completed_by', 200)->nullable();
            $t->unique(['occasion_id', 'due_year']);
            $t->index(['status', 'due_year']);
        });
        DB::statement("alter table occasion_verifications add constraint occasion_verifications_status check ((status = 'open' and completed_at is null) or (status = 'completed' and completed_at is not null and completed_by is not null))");
        RowLevelSecurity::enable('occasion_verifications', sharesAgencyRows: true);

        Schema::create('occasion_announcements', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('occasion_id')->constrained('occasions')->cascadeOnDelete();
            $t->foreignUuid('client_id')->nullable()->constrained('clients');
            $t->unsignedSmallInteger('year');
            $t->date('announced_date');
            $t->string('source_url', 2048);
            $t->date('announced_on');
            $t->string('recorded_by', 200);
            $t->timestampTz('created_at', 6);
            $t->unique(['occasion_id', 'year']);
        });
        DB::statement("alter table occasion_announcements add constraint occasion_announcements_source check (source_url like 'https://%' and length(recorded_by) > 0)");
        DB::statement('alter table occasion_announcements add constraint occasion_announcements_year check (extract(year from announced_date)::int between year and year + 1)');
        RowLevelSecurity::enable('occasion_announcements', sharesAgencyRows: true);
        // A recorded announcement is evidence: append-only.
        DB::statement('revoke update, delete, truncate on occasion_announcements from orbit_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('occasion_announcements');
        Schema::dropIfExists('occasion_verifications');
        Schema::dropIfExists('intel_requests');
    }
};
