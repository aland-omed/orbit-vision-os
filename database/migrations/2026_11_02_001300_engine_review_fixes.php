<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review fixes for p1.workflow_engine_v0 (docs/DECISIONS.md D3, H1, M1, M4). Additive: new
 * columns, a widened check constraint (one more allowed reason), and a stricter trigger body.
 */
return new class extends Migration
{
    public function up(): void
    {
        // M4: each start of a step row has its own identity; H1: attempts of the current start.
        DB::statement('alter table run_steps add column start_count integer not null default 0');
        DB::statement('alter table run_steps add column start_attempts integer not null default 0');
        // D3: the durable "approval owed" marker for a completed gated step.
        DB::statement('alter table run_steps add column awaiting_approval_kind varchar(32)');

        // M1: `paused` joins the blocker reasons (widening only).
        DB::statement('alter table blockers drop constraint blockers_reason_check');
        DB::statement("alter table blockers add constraint blockers_reason_check check (reason_code in ('budget', 'policy', 'approval', 'invalid_output', 'recovery', 'human', 'paused'))");

        // LOW: a handoff's receiving step must be in the same run and client as its sender.
        DB::statement(<<<'SQL'
            create or replace function orbit_inherit_step_client() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            declare step_client uuid;
            declare step_run uuid;
            declare step_ref uuid;
            declare to_client uuid;
            declare to_run uuid;
            begin
              step_ref := (to_jsonb(new) ->> case when tg_table_name = 'handoffs' then 'from_step_id' else 'step_id' end)::uuid;
              select client_id, run_id into step_client, step_run from public.run_steps where id = step_ref;
              if not found then
                raise exception '%: step % not found', tg_table_name, step_ref;
              end if;
              if new.run_id is distinct from step_run then
                raise exception '%.run_id % does not match the step''s run %', tg_table_name, new.run_id, step_run;
              end if;
              if new.client_id is null then
                new.client_id := step_client;
              elsif new.client_id is distinct from step_client then
                raise exception '%.client_id % does not match the step''s client %', tg_table_name, new.client_id, step_client;
              end if;
              if tg_table_name = 'handoffs' then
                select client_id, run_id into to_client, to_run from public.run_steps where id = (to_jsonb(new) ->> 'to_step_id')::uuid;
                if not found or to_run is distinct from step_run or to_client is distinct from step_client then
                  raise exception 'handoffs.to_step_id must be a step of the same run and client';
                end if;
              end if;
              return new;
            end $$
            SQL);
    }

    public function down(): void
    {
        DB::statement('alter table blockers drop constraint blockers_reason_check');
        DB::statement("alter table blockers add constraint blockers_reason_check check (reason_code in ('budget', 'policy', 'approval', 'invalid_output', 'recovery', 'human'))");
        DB::statement('alter table run_steps drop column awaiting_approval_kind');
        DB::statement('alter table run_steps drop column start_attempts');
        DB::statement('alter table run_steps drop column start_count');
    }
};
