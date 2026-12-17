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
        Schema::create('execution_reservations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('execution_key', 120)->unique();
            $table->foreignUuid('client_id')->nullable()->constrained('clients');
            $table->foreignUuid('run_id')->nullable()->constrained('workflow_runs');
            $table->foreignUuid('step_id')->nullable()->constrained('run_steps');
            // Not an FK: Director turns have user RLS, accounting has no chat content.
            $table->uuid('director_turn_id')->nullable()->unique();
            $table->unsignedInteger('start_count')->nullable();
            $table->decimal('ceiling_usd', 12, 6);
            $table->string('accounting_status', 24)->default('unknown');
            $table->timestampTz('reserved_at', 6);
            $table->timestampTz('released_at', 6)->nullable();
            $table->index(['run_id', 'released_at']);
            $table->index(['client_id', 'released_at']);
            $table->unique(['step_id', 'start_count']);
        });
        DB::statement('alter table execution_reservations add constraint execution_reservations_ceiling check (ceiling_usd >= 0)');
        DB::statement('alter table execution_reservations add constraint execution_reservations_owner check ((step_id is not null and start_count is not null and director_turn_id is null) or (step_id is null and director_turn_id is not null and start_count is null))');
        DB::statement("alter table execution_reservations add constraint execution_reservations_accounting check (accounting_status in ('unknown', 'estimated', 'confirmed', 'not_incurred', 'not_billable'))");
        DB::select("select set_config('app.scope', 'owner', true)");
        // Legacy records: prior start ceilings were overwritten, so retain conservative liabilities.
        DB::statement(<<<'SQL'
            insert into execution_reservations
              (id, execution_key, client_id, run_id, step_id, start_count, ceiling_usd, accounting_status, reserved_at, released_at)
            select gen_random_uuid(), 'step:' || s.id || ':start:' || n, s.client_id, s.run_id, s.id, n,
              s.max_budget_usd + s.image_budget_usd,
              case when n = s.start_count and s.reservation_released_at is not null then 'estimated' else 'unknown' end,
              coalesce(s.started_at, s.created_at),
              case when n = s.start_count then s.reservation_released_at else null end
            from run_steps s cross join lateral generate_series(case when s.start_count = 0 then 0 else 1 end, s.start_count) n
            where s.max_budget_usd is not null
            SQL);
        // Director RLS is per user: enumerate identifiers only, never read chat content.
        foreach (DB::table('users')->pluck('id') as $userId) {
            DB::select("select set_config('app.user_id', ?, true)", [$userId]);
            DB::insert(<<<'SQL'
                insert into execution_reservations
                  (id, execution_key, director_turn_id, ceiling_usd, accounting_status, reserved_at, released_at)
                select gen_random_uuid(), 'director:' || id, id, ?,
                  case when result is not null then 'estimated' else 'unknown' end,
                  coalesce(started_at, created_at), case when result is not null then finished_at else null end
                from director_turns where status not in ('test_mode', 'unavailable')
                SQL, [(string) config('orbit.director.max_budget_usd')]);
        }
        DB::select("select set_config('app.user_id', '', true)");
        DB::select("select set_config('app.scope', '', true)");
        RowLevelSecurity::enable('execution_reservations');
        DB::statement('revoke delete, truncate on execution_reservations from orbit_app');
        foreach (['run_steps', 'director_turns'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->string('accounting_status', 24)->default('unknown'));
        }
    }

    public function down(): void
    {
        // Explicit rollback drops only the new accounting structures, never business data.
        Schema::dropIfExists('execution_reservations');
        foreach (['run_steps', 'director_turns'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('accounting_status'));
        }
    }
};
