<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The office snapshot looks up the latest event of each active step. */
    public function up(): void
    {
        DB::statement('create index events_step_id_seq_index on events (step_id, seq)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists events_step_id_seq_index');
    }
};
