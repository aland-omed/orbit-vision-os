<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Ledger time is compared against month boundaries and replayed; keep microseconds. */
    public function up(): void
    {
        DB::statement('alter table cost_ledger alter column occurred_at type timestamptz(6)');
    }

    public function down(): void
    {
        DB::statement('alter table cost_ledger alter column occurred_at type timestamptz(0)');
    }
};
