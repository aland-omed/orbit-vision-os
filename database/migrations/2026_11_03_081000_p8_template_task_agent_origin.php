<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * p8.security M6: a template task an agent asked for waits for the owner (`awaiting_owner`), is capped per run and per
 * day by `origin` and `run_id`, and sends Codex the composed screenshot only when `screenshot_allowed`. Additive:
 * existing rows are owner tasks and keep their screenshots.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table template_tasks alter column status type varchar(20)');
        DB::statement('alter table template_tasks drop constraint template_tasks_status_check');
        DB::statement("alter table template_tasks add constraint template_tasks_status_check check (status in ('awaiting_owner', 'queued', 'running', 'succeeded', 'failed', 'needs_review', 'merged', 'rejected'))");
        DB::statement("alter table template_tasks add column origin varchar(8) not null default 'owner'");
        DB::statement('alter table template_tasks add column run_id uuid null');
        DB::statement('alter table template_tasks add column screenshot_allowed boolean not null default true');
        DB::statement("alter table template_tasks add constraint template_tasks_origin_check check (origin in ('owner', 'agent'))");
        DB::statement("create index template_tasks_agent_open_idx on template_tasks (origin, status, created_at) where origin = 'agent'");
    }

    public function down(): void
    {
        DB::statement('drop index template_tasks_agent_open_idx');
        DB::statement('alter table template_tasks drop column screenshot_allowed, drop column run_id, drop column origin');
    }
};
