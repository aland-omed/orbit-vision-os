<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive. A per-client AI pause (read by the agent's policy gate through
 * `GET /internal/v1/policy/state`, and by the dispatcher), and the session store's lookup index on
 * `session_transcripts` by entry uuid (p0.session_store). The index is created by the schema owner;
 * grants are unchanged (orbit_sessions only, orbit_app none).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->timestampTz('ai_paused_at', 6)->nullable();
            $table->foreignUuid('ai_paused_by')->nullable()->constrained('users');
        });
        DB::statement("create index if not exists session_transcripts_entry_uuid_index on session_transcripts (project_key, session_id, subpath, (entry->>'uuid'))");
    }

    public function down(): void
    {
        DB::statement('drop index if exists session_transcripts_entry_uuid_index');
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('ai_paused_by');
            $table->dropColumn('ai_paused_at');
        });
    }
};
