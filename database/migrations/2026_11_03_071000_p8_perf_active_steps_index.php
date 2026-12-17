<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * p8.perf: the office snapshot groups active steps by role and picks each run's current step. Active
     * steps are a tiny, stable subset of a table that only grows, so a partial index serves both reads.
     */
    public function up(): void
    {
        DB::statement("create index run_steps_active_index on run_steps (run_id, role_key) where status in ('running', 'blocked', 'queued', 'failed')");
    }

    public function down(): void
    {
        DB::statement('drop index if exists run_steps_active_index');
    }
};
