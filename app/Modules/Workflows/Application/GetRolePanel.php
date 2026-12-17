<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Costs\Domain\Usd;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Domain\InvalidPanelCursor;
use App\Modules\Workflows\Domain\StepNotInPanel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * The agent panel (`GET /api/v1/roles/{key}`, docs/API-CONTRACTS.md section A). Every tab is a
 * query over persisted rows: `run_steps`, the step's latest `tool.invoked` event, open `blockers`,
 * `handoffs`, step output and `cost_ledger` joined through the role's steps. Nothing is invented:
 * an empty tab is an empty list.
 *
 * Queries are raw SQL under whatever database scope the caller set, so row-level security decides
 * what is visible; the controller narrows to the client focus with a client scope as well as the
 * `client_id` filter here. Runs of `testing_*` definitions are left out unless `$includeTesting`.
 *
 * A starting step (running, a start counted, no session stored yet) shows as `queued`, as in the
 * office snapshot: nobody works on it until the agent confirms (docs/PROTOCOLS.md section 9).
 */
final readonly class GetRolePanel
{
    public const TABS = ['now', 'history', 'outputs', 'interactions', 'cost', 'step'];

    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    /** `output` larger than this many bytes of JSON is cut to a string (`truncated: true`). */
    public const OUTPUT_MAX_BYTES = 20_480;

    private const SHOWN_STATUS = "(case when s.status = 'running' and s.session_id is null and s.start_count > 0 then 'queued' else s.status end)";

    /** Step statuses in non-terminal runs and the state they show, strongest first (GetOfficeSnapshot). */
    private const STATES = ['running' => 'working', 'blocked' => 'blocked', 'queued' => 'queued', 'failed' => 'failed'];

    /**
     * @param  array{key: string, name: string, department: string, model: string}  $role
     * @param  array<string, mixed>  $ask  AskRole::availability
     * @return array{role: array<string, mixed>, tab: string, data: array<string, mixed>}
     *
     * @throws StepNotInPanel for `step` when the step is not this role's, not visible or not in focus
     */
    public function handle(array $role, array $ask, string $tab, ?ClientId $focus, bool $includeTesting, int $limit = self::DEFAULT_LIMIT, ?string $before = null, ?CarbonImmutable $now = null, ?string $stepId = null): array
    {
        if (! in_array($tab, self::TABS, true)) {
            throw new InvalidArgumentException("Unknown tab {$tab}.");
        }
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $filter = new RolePanelFilter($role['key'], $focus?->value, $includeTesting);

        $data = match ($tab) {
            'now' => $this->now($filter, $limit),
            'history' => $this->history($filter, $limit, $before),
            'outputs' => $this->outputs($filter, $limit),
            'interactions' => $this->interactions($filter, $limit),
            'cost' => $this->cost($filter, $limit, $now ?? CarbonImmutable::now()),
            'step' => $this->step($filter, $stepId ?? throw new InvalidArgumentException('The step tab needs a step id.')),
        };

        return [
            'role' => $role + $this->state($filter) + ['ask' => $ask],
            'tab' => $tab,
            'data' => $data,
        ];
    }

    /** @return array{state: string, since_seq: int|null} */
    private function state(RolePanelFilter $f): array
    {
        [$where, $bindings] = $f->steps('s', 'r');
        $rows = DB::select(
            'select '.self::SHOWN_STATUS." as status,
                    (select max(e.seq) from events e where e.step_id = any(array_agg(s.id))) as since_seq
             from run_steps s
             join workflow_runs r on r.id = s.run_id and r.status in ('queued', 'running', 'blocked')
             where {$where} and (s.status in ('running', 'blocked', 'queued')
                or (s.status = 'failed' and not exists (
                    select 1 from run_steps later where later.run_id = s.run_id and later.key = s.key and later.attempt > s.attempt)))
             group by 1",
            $bindings,
        );
        $byStatus = [];
        $since = null;
        foreach ($rows as $row) {
            $byStatus[(string) $row->status] = true;
            if ($row->since_seq !== null) {
                $since = max($since ?? 0, (int) $row->since_seq);
            }
        }
        $state = 'idle';
        foreach (self::STATES as $status => $shown) {
            if (isset($byStatus[$status])) {
                $state = $shown;
                break;
            }
        }

        return ['state' => $state, 'since_seq' => $since];
    }

    /** @return array{steps: list<array<string, mixed>>} */
    private function now(RolePanelFilter $f, int $limit): array
    {
        [$where, $bindings] = $f->steps('s', 'r');
        $rows = DB::select(
            'select s.id, s.run_id, s.client_id, c.name as client_name, r.definition_key, s.key, '.self::SHOWN_STATUS." as status,
                    s.attempt, s.started_at, s.heartbeat_at, s.awaiting_approval_kind,
                    (select a.id from approvals a where a.step_id = s.id and a.status = 'pending' order by a.created_at limit 1) as approval_id,
                    t.payload->>'tool' as tool_name, t.payload->'ok' as tool_ok, t.occurred_at as tool_at,
                    b.reason_code as blocker_reason, b.detail as blocker_detail
             from run_steps s
             join workflow_runs r on r.id = s.run_id
             left join clients c on c.id = s.client_id
             left join lateral (select e.payload, e.occurred_at from events e
                 where e.step_id = s.id and e.type = 'tool.invoked' order by e.seq desc limit 1) t on true
             left join lateral (select x.reason_code, x.detail from blockers x
                 where x.step_id = s.id and x.resolved_at is null order by x.created_at desc, x.id desc limit 1) b on true
             where {$where} and (s.status in ('pending', 'queued', 'running', 'blocked')
                or (s.status = 'completed' and s.awaiting_approval_kind is not null and r.status not in ('completed', 'cancelled')))
             order by s.created_at desc, s.id desc
             limit ?",
            [...$bindings, $limit],
        );

        return ['steps' => array_values(array_map(fn (stdClass $r): array => [
            'step_id' => $r->id,
            'run_id' => $r->run_id,
            'client_id' => $r->client_id,
            'client_name' => $r->client_name,
            'definition_key' => $r->definition_key,
            'step_key' => $r->key,
            'status' => $r->status,
            'attempt' => (int) $r->attempt,
            'started_at' => self::iso($r->started_at),
            'heartbeat_at' => self::iso($r->heartbeat_at),
            'last_tool' => self::lastTool($r),
            'blocker' => self::blocker($r),
            'awaiting_approval_kind' => $r->awaiting_approval_kind,
            'approval_id' => $r->approval_id,
        ], $rows))];
    }

    /**
     * One step of this role, followed by the panel after an ask (review L2): status, the open
     * blocker, the last tool and, once completed, the output.
     *
     * @return array{step: array<string, mixed>}
     */
    private function step(RolePanelFilter $f, string $stepId): array
    {
        [$where, $bindings] = $f->steps('s', 'r');
        $r = DB::selectOne(
            'select s.id, s.run_id, s.client_id, c.name as client_name, r.definition_key, s.key, '.self::SHOWN_STATUS." as status, s.status as raw_status,
                    s.attempt, s.started_at, s.heartbeat_at, s.finished_at, s.awaiting_approval_kind,
                    (select a.id from approvals a where a.step_id = s.id and a.status = 'pending' order by a.created_at limit 1) as approval_id,
                    s.output->>'summary_for_next_role' as summary, (s.output->'output')::text as output,
                    (select l.id from run_steps l where l.run_id = s.run_id and l.key = s.key order by l.attempt desc limit 1) as latest_id,
                    t.payload->>'tool' as tool_name, t.payload->'ok' as tool_ok, t.occurred_at as tool_at,
                    b.reason_code as blocker_reason, b.detail as blocker_detail
             from run_steps s
             join workflow_runs r on r.id = s.run_id
             left join clients c on c.id = s.client_id
             left join lateral (select e.payload, e.occurred_at from events e
                 where e.step_id = s.id and e.type = 'tool.invoked' order by e.seq desc limit 1) t on true
             left join lateral (select x.reason_code, x.detail from blockers x
                 where x.step_id = s.id and x.resolved_at is null order by x.created_at desc, x.id desc limit 1) b on true
             where {$where} and s.id = ?",
            [...$bindings, strtolower($stepId)],
        );
        if (! $r instanceof stdClass) {
            throw new StepNotInPanel('No such step for this role.');
        }
        $completed = $r->raw_status === 'completed';
        [$output, $truncated] = $completed ? self::trimmed($r->output) : [null, false];

        return ['step' => [
            'step_id' => $r->id,
            'run_id' => $r->run_id,
            'client_id' => $r->client_id,
            'client_name' => $r->client_name,
            'definition_key' => $r->definition_key,
            'step_key' => $r->key,
            'status' => $r->status,
            'attempt' => (int) $r->attempt,
            'started_at' => self::iso($r->started_at),
            'heartbeat_at' => self::iso($r->heartbeat_at),
            'ended_at' => self::iso($r->finished_at),
            'last_tool' => self::lastTool($r),
            'blocker' => self::blocker($r),
            'awaiting_approval_kind' => $r->awaiting_approval_kind,
            'approval_id' => $r->approval_id,
            'latest_attempt_step_id' => $r->latest_id,
            'summary_for_next_role' => $completed ? $r->summary : null,
            'output' => $output,
            'truncated' => $truncated,
        ]];
    }

    /** @return array{steps: list<array<string, mixed>>, next_before: string|null} */
    private function history(RolePanelFilter $f, int $limit, ?string $before): array
    {
        [$where, $bindings] = $f->steps('s', 'r');
        $cursor = '';
        if ($before !== null) {
            // The cursor must be one of this role's visible terminal steps; RLS hides the rest.
            $anchor = DB::selectOne(
                "select s.created_at, s.id from run_steps s join workflow_runs r on r.id = s.run_id
                 where {$where} and s.id = ? and s.status in ('completed', 'failed', 'interrupted', 'cancelled')",
                [...$bindings, strtolower($before)],
            );
            if ($anchor === null) {
                throw new InvalidPanelCursor('The before cursor is not a step in this history.');
            }
            $cursor = ' and (s.created_at, s.id) < (?::timestamptz, ?::uuid)';
            $bindings = [...$bindings, $anchor->created_at, $anchor->id];
        }
        $rows = DB::select(
            "select s.id, s.run_id, c.name as client_name, r.definition_key, s.key, s.status, s.attempt, s.started_at, s.finished_at,
                    extract(epoch from (s.finished_at - s.started_at)) as duration_s
             from run_steps s
             join workflow_runs r on r.id = s.run_id
             left join clients c on c.id = s.client_id
             where {$where} and s.status in ('completed', 'failed', 'interrupted', 'cancelled'){$cursor}
             order by s.created_at desc, s.id desc
             limit ?",
            [...$bindings, $limit + 1],
        );
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        return [
            'steps' => array_values(array_map(fn (stdClass $r): array => [
                'step_id' => $r->id,
                'run_id' => $r->run_id,
                'client_name' => $r->client_name,
                'definition_key' => $r->definition_key,
                'step_key' => $r->key,
                'status' => $r->status,
                'attempt' => (int) $r->attempt,
                'started_at' => self::iso($r->started_at),
                'ended_at' => self::iso($r->finished_at),
                'duration_s' => $r->duration_s === null ? null : max(0, (int) round((float) $r->duration_s)),
            ], $rows)),
            'next_before' => $more && $rows !== [] ? (string) $rows[count($rows) - 1]->id : null,
        ];
    }

    /** @return array{outputs: list<array<string, mixed>>} */
    private function outputs(RolePanelFilter $f, int $limit): array
    {
        [$where, $bindings] = $f->steps('s', 'r');
        $rows = DB::select(
            "select s.id, s.run_id, c.name as client_name, s.key, s.finished_at,
                    s.output->>'summary_for_next_role' as summary, (s.output->'output')::text as output
             from run_steps s
             join workflow_runs r on r.id = s.run_id
             left join clients c on c.id = s.client_id
             where {$where} and s.status = 'completed' and s.output is not null
             order by s.finished_at desc nulls last, s.id desc
             limit ?",
            [...$bindings, $limit],
        );

        return ['outputs' => array_values(array_map(function (stdClass $r): array {
            [$output, $truncated] = self::trimmed($r->output);

            return [
                'step_id' => $r->id,
                'run_id' => $r->run_id,
                'client_name' => $r->client_name,
                'step_key' => $r->key,
                'completed_at' => self::iso($r->finished_at),
                'summary_for_next_role' => $r->summary,
                'output' => $output,
                'truncated' => $truncated,
            ];
        }, $rows))];
    }

    /** @return array{handoffs: list<array<string, mixed>>, consultations: list<array<string, mixed>>} */
    private function interactions(RolePanelFilter $f, int $limit): array
    {
        [$where, $bindings] = $f->runs('h', 'r');
        $rows = DB::select(
            "select h.id, h.run_id, h.client_id, c.name as client_name, h.summary, h.created_at,
                    fs.id as from_id, fs.key as from_key, fs.role_key as from_role, ts.id as to_id, ts.key as to_key, ts.role_key as to_role
             from handoffs h
             join run_steps fs on fs.id = h.from_step_id
             join run_steps ts on ts.id = h.to_step_id
             join workflow_runs r on r.id = h.run_id
             left join clients c on c.id = h.client_id
             where {$where} and (fs.role_key = ? or ts.role_key = ?)
             order by h.created_at desc, h.id desc
             limit ?",
            [...$bindings, $f->roleKey, $f->roleKey, $limit],
        );

        [$cWhere, $cBindings] = $f->runs('c', 'r');
        $consultations = DB::select(
            "select c.id, c.run_id, c.client_id, cl.name as client_name, c.from_role, c.to_role, c.asking_step_id, c.consulted_step_id,
                    c.question, c.answer, c.status, c.cost_usd::text as cost_usd, c.created_at, c.answered_at
             from consultations c
             join workflow_runs r on r.id = c.run_id
             left join clients cl on cl.id = c.client_id
             where {$cWhere} and (c.from_role = ? or c.to_role = ?)
             order by c.created_at desc, c.id desc
             limit ?",
            [...$cBindings, $f->roleKey, $f->roleKey, $limit],
        );

        return [
            'handoffs' => array_values(array_map(function (stdClass $r) use ($f): array {
                $out = $r->from_role === $f->roleKey;

                return [
                    'id' => $r->id,
                    'direction' => $out ? 'out' : 'in',
                    'other_role' => $out ? $r->to_role : $r->from_role,
                    'step_id' => $out ? $r->from_id : $r->to_id,
                    'run_id' => $r->run_id,
                    'client_id' => $r->client_id,
                    'client_name' => $r->client_name,
                    'from_step_key' => $r->from_key,
                    'to_step_key' => $r->to_key,
                    'summary' => $r->summary,
                    'created_at' => self::iso($r->created_at),
                ];
            }, $rows)),
            'consultations' => array_values(array_map(function (stdClass $r) use ($f): array {
                $out = $r->from_role === $f->roleKey;

                return [
                    'id' => $r->id,
                    'direction' => $out ? 'out' : 'in',
                    'other_role' => $out ? $r->to_role : $r->from_role,
                    'step_id' => $out ? $r->asking_step_id : $r->consulted_step_id,
                    'run_id' => $r->run_id,
                    'client_id' => $r->client_id,
                    'client_name' => $r->client_name,
                    'question' => $r->question,
                    'answer' => $r->answer,
                    'status' => $r->status,
                    'cost_usd_estimate' => (string) Usd::of((string) $r->cost_usd),
                    'created_at' => self::iso($r->created_at),
                    'answered_at' => self::iso($r->answered_at),
                ];
            }, $consultations)),
        ];
    }

    /** @return array<string, mixed> */
    private function cost(RolePanelFilter $f, int $limit, CarbonImmutable $now): array
    {
        $local = $now->setTimezone((string) config('orbit.agency_timezone'));
        $dayFrom = $local->startOfDay()->utc()->format('Y-m-d H:i:s.u\Z');
        $dayTo = $local->startOfDay()->addDay()->utc()->format('Y-m-d H:i:s.u\Z');
        $monthFrom = $local->startOfMonth()->utc()->format('Y-m-d H:i:s.u\Z');
        $monthTo = $local->startOfMonth()->addMonth()->utc()->format('Y-m-d H:i:s.u\Z');

        [$where, $bindings] = $f->steps('s', 'r');
        $from = 'from cost_ledger l join run_steps s on s.id = l.step_id join workflow_runs r on r.id = s.run_id';
        $byModel = DB::select(
            "select coalesce(l.model, 'unknown') as model,
                    coalesce(sum(l.usd_estimate), 0)::text as month,
                    coalesce(sum(l.usd_estimate) filter (where l.occurred_at >= ? and l.occurred_at < ?), 0)::text as today
             {$from} where {$where} and l.occurred_at >= ? and l.occurred_at < ?
             group by 1 order by 1",
            [$dayFrom, $dayTo, ...$bindings, $monthFrom, $monthTo],
        );
        $recent = DB::select(
            "select l.occurred_at, l.step_id, l.model, l.usd_estimate::text as usd {$from} where {$where}
             order by l.occurred_at desc, l.id desc limit ?",
            [...$bindings, $limit],
        );

        $month = Usd::zero();
        $today = Usd::zero();
        $models = [];
        foreach ($byModel as $row) {
            $month = $month->plus(Usd::of((string) $row->month));
            $today = $today->plus(Usd::of((string) $row->today));
            $models[(string) $row->model] = (string) Usd::of((string) $row->month);
        }

        return [
            'estimate' => true,
            'month_usd' => (string) $month,
            'today_usd' => (string) $today,
            // A map stays a JSON object when empty.
            'by_model' => (object) $models,
            'recent' => array_values(array_map(fn (stdClass $r): array => [
                'occurred_at' => self::iso($r->occurred_at),
                'step_id' => $r->step_id,
                'model' => $r->model,
                'usd_estimate' => (string) Usd::of((string) $r->usd),
            ], $recent)),
        ];
    }

    /**
     * The envelope's `output` as stored, or its JSON text cut to OUTPUT_MAX_BYTES on a UTF-8
     * boundary when larger.
     *
     * @return array{0: mixed, 1: bool}
     */
    private static function trimmed(?string $json): array
    {
        if ($json === null) {
            return [null, false];
        }
        if (strlen($json) <= self::OUTPUT_MAX_BYTES) {
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

            return [$decoded, false];
        }

        return [mb_strcut($json, 0, self::OUTPUT_MAX_BYTES, 'UTF-8'), true];
    }

    /** @return array{tool: mixed, ok: bool|null, at: string|null}|null */
    private static function lastTool(stdClass $r): ?array
    {
        return $r->tool_at === null ? null : [
            'tool' => $r->tool_name,
            'ok' => match ($r->tool_ok) {
                'true' => true,
                'false' => false,
                default => null,
            },
            'at' => self::iso($r->tool_at),
        ];
    }

    /** @return array{reason_code: mixed, detail: stdClass}|null */
    private static function blocker(stdClass $r): ?array
    {
        return $r->blocker_reason === null ? null : [
            'reason_code' => $r->blocker_reason,
            'detail' => self::object($r->blocker_detail),
        ];
    }

    /** A jsonb object column, decoded so that `{}` stays an object. */
    private static function object(?string $json): stdClass
    {
        $value = $json === null ? null : json_decode($json, false);

        return $value instanceof stdClass ? $value : new stdClass;
    }

    private static function iso(?string $timestamp): ?string
    {
        return $timestamp === null ? null : CarbonImmutable::parse($timestamp)->utc()->toIso8601ZuluString('microsecond');
    }
}
