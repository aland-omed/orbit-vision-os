<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Replay orders and paces events by occurred_at; keep the microseconds producers send. */
    public function up(): void
    {
        DB::statement('alter table events alter column occurred_at type timestamptz(6)');
        DB::statement('create index events_occurred_at_index on events (occurred_at)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists events_occurred_at_index');
        DB::statement('alter table events alter column occurred_at type timestamptz(0)');
    }
};
