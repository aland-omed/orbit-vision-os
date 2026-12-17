<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Schedule occurrences can be re-claimed after a failure or an abandoned run (attempts), and a
     * step's budget reservation stays open until it is explicitly released: an interrupted attempt's
     * spend is unknown, so its reservation keeps counting (rule 7).
     */
    public function up(): void
    {
        DB::statement('alter table schedule_runs add column attempts integer not null default 1');
        DB::statement('alter table run_steps add column reservation_released_at timestamptz(6)');
        DB::statement('drop index if exists run_steps_reserving_index');
        DB::statement('create index run_steps_open_reservation_index on run_steps (run_id) where max_budget_usd is not null and reservation_released_at is null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists run_steps_open_reservation_index');
        DB::statement("create index run_steps_reserving_index on run_steps (run_id) where status = 'running'");
        DB::statement('alter table run_steps drop column reservation_released_at');
        DB::statement('alter table schedule_runs drop column attempts');
    }
};
