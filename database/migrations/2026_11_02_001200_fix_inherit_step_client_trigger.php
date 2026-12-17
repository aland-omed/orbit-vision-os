<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `orbit_inherit_step_client` from 001100 named `new.from_step_id` on context_packs, where PL/pgSQL
 * fails at run time because the record has no such field. The step column is read through jsonb,
 * so one function serves both tables. Replaces the function body only (additive).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function orbit_inherit_step_client() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            declare step_client uuid;
            declare step_run uuid;
            declare step_ref uuid;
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
              return new;
            end $$
            SQL);
    }

    public function down(): void
    {
        // The 001100 body is not restored: it could not insert into context_packs.
    }
};
