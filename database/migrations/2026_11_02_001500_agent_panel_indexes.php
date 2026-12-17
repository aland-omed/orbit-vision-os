<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The agent panel (`GET /api/v1/roles/{key}`, p1.agent_panel) reads one role's steps newest
     * first with a (created_at, id) cursor, and each listed step's latest `tool.invoked` event.
     * Additive only.
     */
    public function up(): void
    {
        DB::statement('create index run_steps_role_created_index on run_steps (role_key, created_at desc, id desc)');
        DB::statement("create index events_tool_invoked_step_seq_index on events (step_id, seq desc) where type = 'tool.invoked'");
    }

    public function down(): void
    {
        DB::statement('drop index if exists events_tool_invoked_step_seq_index');
        DB::statement('drop index if exists run_steps_role_created_index');
    }
};
