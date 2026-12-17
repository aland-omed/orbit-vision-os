<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A started step reserves its ceiling (agent budget plus image budget) until its ledger spend
     * replaces the reservation, so parallel steps cannot overspend a run or a client's month.
     * Totals move to the ledger's precision.
     */
    public function up(): void
    {
        DB::statement('alter table run_steps add column max_budget_usd numeric(12,6)');
        DB::statement('alter table run_steps add column image_budget_usd numeric(12,6) not null default 0');
        DB::statement('alter table run_steps alter column cost_usd type numeric(12,6)');
        DB::statement('alter table workflow_runs alter column cost_usd type numeric(12,6)');
        DB::statement("create index run_steps_reserving_index on run_steps (run_id) where status = 'running'");
    }

    public function down(): void
    {
        DB::statement('drop index if exists run_steps_reserving_index');
        DB::statement('alter table workflow_runs alter column cost_usd type numeric(10,4)');
        DB::statement('alter table run_steps alter column cost_usd type numeric(10,4)');
        DB::statement('alter table run_steps drop column image_budget_usd');
        DB::statement('alter table run_steps drop column max_budget_usd');
    }
};
