<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * p8.perf: the office snapshot reads only active runs (newest 50) and joins their steps. Finished runs
     * are the vast majority and grow without bound, so a partial index keeps this read independent of history.
     */
    public function up(): void
    {
        DB::statement("create index workflow_runs_active_index on workflow_runs (created_at desc, id) where status in ('queued', 'running', 'blocked', 'awaiting_approval')");
    }

    public function down(): void
    {
        DB::statement('drop index if exists workflow_runs_active_index');
    }
};
