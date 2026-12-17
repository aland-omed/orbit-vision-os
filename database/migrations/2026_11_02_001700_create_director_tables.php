<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * p1.director: one Director session per user and the user's turns, isolated per user by RLS on
 * `user_id` against the `app.user_id` setting (DatabaseScope), whatever `app.scope` says, so not
 * even the owner scope reads another user's Director history. The SDK session id lives only in
 * `director_sessions.session_id`. Capability tokens gain the user and turn binding of ADR 0013.
 * Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('director_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('session_id', 128)->nullable();
            $table->string('status', 16)->default('new');
            $table->timestampTz('last_turn_at', 6)->nullable();
            $table->timestampsTz(6);
        });
        DB::statement("alter table director_sessions add constraint director_sessions_status_check check (status in ('new', 'active', 'closed'))");

        Schema::create('director_turns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('director_session_id')->constrained('director_sessions')->cascadeOnDelete();
            $table->string('idempotency_key', 64);
            $table->string('request_hash', 64);
            $table->text('text');
            $table->jsonb('attachments');
            $table->string('status', 16);
            $table->jsonb('cards')->default(DB::raw("'[]'::jsonb"));
            $table->text('reply_text')->default('');
            $table->jsonb('result')->nullable();
            $table->jsonb('error')->nullable();
            $table->unsignedInteger('last_delta_seq')->default(0);
            $table->timestampTz('started_at', 6)->nullable();
            $table->timestampTz('finished_at', 6)->nullable();
            $table->timestampsTz(6);
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'created_at']);
        });
        DB::statement("alter table director_turns add constraint director_turns_status_check check (status in ('starting', 'running', 'completed', 'interrupted', 'failed', 'test_mode', 'unavailable'))");
        DB::statement("create index director_turns_open_index on director_turns (user_id) where status in ('starting', 'running')");

        foreach (['director_sessions', 'director_turns'] as $table) {
            $own = "user_id = nullif(current_setting('app.user_id', true), '')::uuid";
            DB::statement("alter table {$table} enable row level security");
            DB::statement("alter table {$table} force row level security");
            DB::statement("create policy {$table}_own on {$table} for all using ({$own}) with check ({$own})");
        }
        DB::statement('revoke truncate on director_sessions, director_turns from orbit_app');

        Schema::table('capability_tokens', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->nullable()->constrained('users');
            $table->foreignUuid('director_turn_id')->nullable()->constrained('director_turns');
            $table->index('director_turn_id');
        });
        // A write-capable all-clients token exists only as a per-turn Director token (ADR 0013).
        DB::statement("alter table capability_tokens add constraint capability_tokens_director_binding_check check ((user_id is null) = (director_turn_id is null) and (director_turn_id is null or (role_key = 'director' and client_id is null)))");
    }

    public function down(): void
    {
        DB::statement('alter table capability_tokens drop constraint if exists capability_tokens_director_binding_check');
        Schema::table('capability_tokens', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('director_turn_id');
            $table->dropConstrainedForeignId('user_id');
        });
        Schema::dropIfExists('director_turns');
        Schema::dropIfExists('director_sessions');
    }
};
