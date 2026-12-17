<?php

declare(strict_types=1);

namespace App\Modules\Events\Application;

use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Office state rebuilt from persisted rows only.
 *
 * A role's state comes from its active `run_steps` (the status Laravel owns), not from the latest
 * event: concurrent steps for different clients, late hook events and cancelled runs therefore
 * cannot leave a role looking busy or idle by accident. A starting step (running, but the agent's
 * session id not stored yet) shows as queued: nobody is working on it until the agent confirms. Events only supply the detail (`since_seq`).
 */
final class GetOfficeSnapshot
{
    /** Step statuses in non-terminal runs and the office state they show, strongest first. */
    private const STATES = ['running' => 'working', 'blocked' => 'blocked', 'queued' => 'queued', 'failed' => 'failed'];

    /** @return array<string, mixed> */
    public function handle(): array
    {
        // Cursor first: a step change and its event commit together, so roles read after the
        // cursor are at least as new as it. Read the other way round, a newer cursor could label
        // older role states and the client would never re-read past it.
        $lastSeq = (int) DB::table('events')->max('seq');

        $active = collect(DB::select(
            "select s.role_key, (case when s.status = 'running' and s.session_id is null and s.start_count > 0 then 'queued' else s.status end) as status, count(*) as steps,
                    max(last_event.seq) as since_seq
             from run_steps s
             join workflow_runs r on r.id = s.run_id and r.status in ('queued', 'running', 'blocked')
             left join lateral (select max(e.seq) as seq from events e where e.step_id = s.id) last_event on true
             where s.status in ('running', 'blocked', 'queued')
                or (s.status = 'failed' and not exists (
                    select 1 from run_steps later where later.run_id = s.run_id and later.key = s.key and later.attempt > s.attempt))
             group by s.role_key, 2",
        ))->groupBy('role_key');

        /** @var list<array{key: string, name: string, department: string}> $roles */
        $roles = config('orbit.roles');

        return [
            'roles' => array_map(function (array $role) use ($active): array {
                $rows = $active->get($role['key'], collect())->keyBy('status');
                $state = 'idle';
                foreach (self::STATES as $status => $shown) {
                    if ($rows->has($status)) {
                        $state = $shown;
                        break;
                    }
                }

                return $role + [
                    'state' => $state,
                    'active_steps' => (int) $rows->whereIn('status', ['running', 'blocked', 'queued'])->sum('steps'),
                    'since_seq' => $rows->max('since_seq') === null ? null : (int) $rows->max('since_seq'),
                ];
            }, $roles),
            'active_runs' => $this->activeRuns(),
            'pending_approvals' => $this->pendingApprovals(),
            // Events commit in seq order (RecordEvent), so backfilling after this misses nothing.
            'last_seq' => $lastSeq,
        ];
    }

    /**
     * Approvals waiting for a decision (p1.approval), oldest first, under the caller's scope (RLS).
     *
     * @return list<array{id: string, kind: string, run_id: string, step_id: string, role_key: string, client_id: string|null, created_at: string|null}>
     */
    private function pendingApprovals(): array
    {
        $rows = DB::select(
            "select a.id, a.kind, a.run_id, a.step_id, s.role_key, a.client_id, a.created_at
             from approvals a join run_steps s on s.id = a.step_id
             where a.status = 'pending' order by a.created_at, a.id limit 100",
        );

        return array_values(array_map(fn (stdClass $r): array => [
            'id' => (string) $r->id,
            'kind' => (string) $r->kind,
            'run_id' => (string) $r->run_id,
            'step_id' => (string) $r->step_id,
            'role_key' => (string) $r->role_key,
            'client_id' => $r->client_id === null ? null : (string) $r->client_id,
            'created_at' => $r->created_at === null ? null : CarbonImmutable::parse((string) $r->created_at)->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ], $rows));
    }

    /**
     * Active runs with what is happening in them now: `working_steps` (running steps) and the
     * current step (the most recent non-terminal step), so the office shows live activity only
     * where a step is actually working.
     *
     * @return list<array<string, mixed>>
     */
    private function activeRuns(): array
    {
        $runs = WorkflowRun::query()->whereIn('status', ['queued', 'running', 'blocked', 'awaiting_approval'])->latest('created_at')->limit(50)
            ->get(['id', 'client_id', 'definition_key', 'status', 'created_at']);
        if ($runs->isEmpty()) {
            return [];
        }
        $steps = collect(DB::select(
            "select distinct on (run_id) run_id, key, role_key, (case when status = 'running' and session_id is null and start_count > 0 then 'queued' else status end) as status,
                    (select count(*) from run_steps w where w.run_id = s.run_id and w.status = 'running'
                        and not (w.session_id is null and w.start_count > 0)) as working_steps
             from run_steps s
             where run_id = any(?::uuid[]) and status in ('running', 'blocked', 'queued')
             order by run_id, case (case when status = 'running' and session_id is null and start_count > 0 then 'queued' else status end) when 'running' then 0 when 'blocked' then 1 else 2 end, created_at desc, attempt desc, id desc",
            ['{'.$runs->pluck('id')->implode(',').'}'],
        ))->keyBy('run_id');

        return array_values($runs->map(function (WorkflowRun $r) use ($steps): array {
            $step = $steps->get($r->id);

            return [
                'id' => $r->id,
                'client_id' => $r->client_id,
                'definition_key' => $r->definition_key,
                'status' => $r->status,
                'created_at' => $r->created_at?->toIso8601String(),
                'working_steps' => (int) ($step->working_steps ?? 0),
                'current_step' => $step === null ? null : ['key' => $step->key, 'role_key' => $step->role_key, 'status' => $step->status],
            ];
        })->all());
    }
}
