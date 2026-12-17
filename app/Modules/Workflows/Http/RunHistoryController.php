<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Http;

use App\Modules\Identity\Domain\Permission;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Testing\TestingServiceProvider;
use App\Modules\Workflows\Domain\RunStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Execution History reads (p2.history, docs/API-CONTRACTS.md "Phase 2 history"): `GET /api/v1/runs`
 * and `GET /api/v1/runs/{id}`. Raw queries under the caller's database scope, so row-level security
 * decides what is visible. Persisted rows only; an empty section is an empty list.
 */
final class RunHistoryController
{
    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    public const MAX_EVENTS = 500;

    public function index(Request $request): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $input = $request->validate([
            'client' => ['nullable', 'uuid'],
            'definition' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', Rule::in(array_map(fn (RunStatus $s): string => $s->value, RunStatus::cases()))],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
            'before' => ['nullable', 'uuid'],
        ]);
        $limit = (int) ($input['limit'] ?? self::DEFAULT_LIMIT);
        $costs = Gate::allows(Permission::ViewCosts->value);

        $where = ['true'];
        $bind = [];
        if (! TestingServiceProvider::enabled(app())) {
            $where[] = "r.definition_key not like 'testing\\_%'";
        }
        if (isset($input['client'])) {
            $where[] = 'r.client_id = ?';
            $bind[] = strtolower($input['client']);
        }
        if (isset($input['definition'])) {
            $where[] = 'r.definition_key = ?';
            $bind[] = $input['definition'];
        }
        if (isset($input['status'])) {
            $where[] = 'r.status = ?';
            $bind[] = $input['status'];
        }
        if (isset($input['from'])) {
            $where[] = 'r.created_at >= ?';
            $bind[] = CarbonImmutable::parse($input['from'])->utc()->format('Y-m-d H:i:s.u\Z');
        }
        if (isset($input['to'])) {
            $where[] = 'r.created_at < ?';
            $bind[] = CarbonImmutable::parse($input['to'])->utc()->format('Y-m-d H:i:s.u\Z');
        }
        $filtered = implode(' and ', $where);

        $pageWhere = $filtered;
        $pageBind = $bind;
        if (isset($input['before'])) {
            $anchor = DB::selectOne("select r.created_at, r.id from workflow_runs r where {$filtered} and r.id = ?", [...$bind, strtolower($input['before'])]);
            if (! $anchor instanceof stdClass) {
                throw ValidationException::withMessages(['before' => ['Not a run of this list.']]);
            }
            $pageWhere .= ' and (r.created_at, r.id) < (?, ?)';
            $pageBind[] = $anchor->created_at;
            $pageBind[] = $anchor->id;
        }

        $rows = DB::select(
            "select r.id, r.client_id, c.name as client_name, r.definition_key, r.definition_version, r.status, r.outcome,
                    r.created_at, r.started_at, r.finished_at, r.budget_usd, r.cost_usd,
                    (select count(*) from run_steps s where s.run_id = r.id) as step_count
             from workflow_runs r left join clients c on c.id = r.client_id
             where {$pageWhere} order by r.created_at desc, r.id desc limit ?",
            [...$pageBind, $limit + 1],
        );
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        return ApiResponse::ok([
            'runs' => array_map(fn (stdClass $r): array => self::runRow($r, $costs), $rows),
            'next_before' => $more && $rows !== [] ? $rows[count($rows) - 1]->id : null,
        ]);
    }

    public function show(string $run): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $costs = Gate::allows(Permission::ViewCosts->value);
        $id = strtolower($run);

        $r = DB::selectOne(
            'select r.id, r.client_id, c.name as client_name, r.definition_key, r.definition_version, r.status, r.outcome,
                    r.created_at, r.started_at, r.finished_at, r.budget_usd, r.cost_usd, r.trigger,
                    (select count(*) from run_steps s where s.run_id = r.id) as step_count
             from workflow_runs r left join clients c on c.id = r.client_id where r.id = ?',
            [$id],
        );
        if (! $r instanceof stdClass || (! TestingServiceProvider::enabled(app()) && str_starts_with($r->definition_key, 'testing_'))) {
            return ApiResponse::error('not_found', 'Not found.', 404);
        }

        $steps = DB::select(
            'select s.id, s.key, s.role_key, s.status, s.attempt, s.started_at, s.finished_at, s.turns, s.prompt_version,
                    s.accounting_status, s.awaiting_approval_kind, s.parallel_group, s.error, s.cost_usd, s.max_budget_usd,
                    p.version as pack_version, p.token_estimate, p.included_refs
             from run_steps s left join context_packs p on p.step_id = s.id
             where s.run_id = ? order by s.created_at, s.id',
            [$id],
        );
        $tools = DB::select(
            "select e.seq, e.step_id, e.role_key, e.type, e.occurred_at, e.payload from events e
             where e.run_id = ? and e.type in ('tool.invoked', 'tool.denied') order by e.seq",
            [$id],
        );
        $events = DB::select(
            'select e.seq, e.type, e.occurred_at, e.step_id, e.role_key, e.actor, e.summary from events e
             where e.run_id = ? order by e.seq limit ?',
            [$id, self::MAX_EVENTS + 1],
        );
        $consultations = DB::select(
            'select id, asking_step_id, consulted_step_id, from_role, to_role, question, answer, status, cost_usd, created_at, answered_at
             from consultations where run_id = ? order by created_at, id',
            [$id],
        );

        $ledger = [];
        if ($costs) {
            $ledger = DB::select(
                'select occurred_at, step_id, model, operation, usd_estimate::text as usd from cost_ledger where run_id = ? order by occurred_at, id',
                [$id],
            );
        }

        $byModel = [];
        $total = '0';
        foreach ($ledger as $l) {
            $key = $l->model ?? 'unknown';
            $byModel[$key] = bcadd($byModel[$key] ?? '0', $l->usd, 6);
            $total = bcadd($total, $l->usd, 6);
        }

        $time = static fn (?string $v): ?string => $v === null ? null : CarbonImmutable::parse($v)->toIso8601ZuluString('microsecond');
        $json = static fn (mixed $v): mixed => is_string($v) ? json_decode($v, true) : $v;

        return ApiResponse::ok([
            'run' => self::runRow($r, $costs) + ['trigger' => (object) ($json($r->trigger) ?? [])],
            'steps' => array_map(fn (stdClass $s): array => [
                'id' => $s->id,
                'key' => $s->key,
                'role_key' => $s->role_key,
                'status' => $s->status,
                'attempt' => (int) $s->attempt,
                'started_at' => $time($s->started_at),
                'finished_at' => $time($s->finished_at),
                'turns' => (int) $s->turns,
                'prompt_version' => $s->prompt_version,
                'accounting_status' => $s->accounting_status,
                'awaiting_approval_kind' => $s->awaiting_approval_kind,
                'parallel_group' => $s->parallel_group,
                'error' => $json($s->error),
                'cost_usd' => $costs ? self::usd($s->cost_usd) : null,
                'max_budget_usd' => $costs && $s->max_budget_usd !== null ? self::usd($s->max_budget_usd) : null,
                'context_pack' => $s->pack_version === null ? null : [
                    'version' => (int) $s->pack_version,
                    'token_estimate' => (int) $s->token_estimate,
                    'included_refs' => $json($s->included_refs) ?? [],
                ],
            ], $steps),
            'tool_executions' => array_map(function (stdClass $t) use ($json, $time): array {
                $p = (array) ($json($t->payload) ?? []);
                $denied = $t->type === 'tool.denied';

                return [
                    'seq' => (int) $t->seq,
                    'step_id' => $t->step_id,
                    'role_key' => $t->role_key,
                    'tool' => isset($p['tool']) && is_string($p['tool']) ? $p['tool'] : null,
                    'ok' => $denied ? false : (isset($p['ok']) ? (bool) $p['ok'] : null),
                    'denied' => $denied,
                    'duration_ms' => isset($p['duration_ms']) ? (int) $p['duration_ms'] : null,
                    'reason' => isset($p['reason']) && is_string($p['reason']) ? $p['reason'] : null,
                    'occurred_at' => $time($t->occurred_at),
                ];
            }, $tools),
            'events' => array_map(fn (stdClass $e): array => [
                'seq' => (int) $e->seq,
                'type' => $e->type,
                'occurred_at' => $time($e->occurred_at),
                'step_id' => $e->step_id,
                'role_key' => $e->role_key,
                'actor' => $e->actor,
                'summary' => $e->summary,
            ], array_slice($events, 0, self::MAX_EVENTS)),
            'events_truncated' => count($events) > self::MAX_EVENTS,
            'consultations' => array_map(fn (stdClass $c): array => [
                'id' => $c->id,
                'asking_step_id' => $c->asking_step_id,
                'consulted_step_id' => $c->consulted_step_id,
                'from_role' => $c->from_role,
                'to_role' => $c->to_role,
                'question' => $c->question,
                'answer' => $c->answer,
                'status' => $c->status,
                'cost_usd' => $costs ? self::usd($c->cost_usd) : null,
                'created_at' => $time($c->created_at),
                'answered_at' => $time($c->answered_at),
            ], $consultations),
            'costs' => $costs ? [
                'estimate' => true,
                'total_usd' => bcadd($total, '0', 6),
                'by_model' => (object) $byModel,
                'entries' => array_map(fn (stdClass $l): array => [
                    'occurred_at' => $time($l->occurred_at),
                    'step_id' => $l->step_id,
                    'model' => $l->model,
                    'operation' => $l->operation,
                    'usd_estimate' => bcadd($l->usd, '0', 6),
                ], $ledger),
            ] : null,
        ]);
    }

    /** A six-decimal amount string; a value that is not a number is a bug in the row, never rendered as zero. */
    private static function usd(mixed $value): string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value) || ! is_numeric($value)) {
            throw new \UnexpectedValueException('A cost column holds a non-numeric value.');
        }

        return bcadd((string) $value, '0', 6);
    }

    /** @return array<string, mixed> */
    private static function runRow(stdClass $r, bool $costs): array
    {
        $time = static fn (?string $v): ?string => $v === null ? null : CarbonImmutable::parse($v)->toIso8601ZuluString('microsecond');

        return [
            'id' => $r->id,
            'client_id' => $r->client_id,
            'client_name' => $r->client_name,
            'definition_key' => $r->definition_key,
            'definition_version' => (int) $r->definition_version,
            'status' => $r->status,
            'outcome' => $r->outcome,
            'created_at' => $time($r->created_at),
            'started_at' => $time($r->started_at),
            'finished_at' => $time($r->finished_at),
            'step_count' => (int) $r->step_count,
            'budget_usd' => $costs ? self::usd($r->budget_usd) : null,
            'cost_usd' => $costs ? self::usd($r->cost_usd) : null,
        ];
    }
}
