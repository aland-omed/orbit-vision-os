<?php

declare(strict_types=1);

namespace App\Modules\Director\Http;

use App\Modules\Approvals\Domain\ApprovalStatus;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Director\Application\DirectorCards;
use App\Modules\Director\Application\DirectorToolContext;
use App\Modules\Director\Domain\TurnRefused;
use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Events\Application\GetOfficeSnapshot;
use App\Modules\Identity\Application\UserDatabaseScope;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Knowledge\Application\StartOnboarding;
use App\Modules\Knowledge\Domain\ProposalRefused;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Application\StopRun;
use App\Modules\Workflows\Domain\RunNotStoppable;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The Director's tools on `/internal/v1` (docs/API-CONTRACTS.md section B, ADR 0013). The
 * capability middleware has validated the token and set its database scope (`all`, read-only, for
 * the Director). Reads answer under that scope and, for a Director turn token, add a card built
 * from the rows. Writes resolve the user the turn acts for, re-check that user's RBAC, and run the
 * engine's own action inside the user's own database scope, attributed `user:<id>` via director.
 */
final class InternalDirectorToolController
{
    /** At most this many runs per Director turn (security review L4). */
    public const RUNS_PER_TURN = 3;

    public function __construct(private DirectorCards $cards, private UserDatabaseScope $userScope) {}

    /** `graph_read_roles`: role states as in the office snapshot, plus a status card. */
    public function roles(Request $request, GetOfficeSnapshot $snapshot): JsonResponse
    {
        return $this->guard(function () use ($request, $snapshot): JsonResponse {
            $context = DirectorToolContext::optional(AuthenticateCapabilityToken::claims($request));
            $body = DirectorCards::statusBody($snapshot->handle());
            $data = $body;
            if ($context !== null) {
                $data['card'] = $this->cards->issue($context->user->id, $context->turn->id, 'graph_read_roles', 'status', $body);
            }

            return ApiResponse::ok($data);
        });
    }

    /** `graph_read_steps`: the steps of one run visible under the token's scope. */
    public function steps(Request $request): JsonResponse
    {
        $data = $request->validate(['run_id' => ['required', 'uuid']]);
        $run = WorkflowRun::query()->find(strtolower((string) $data['run_id']));
        if (! $run instanceof WorkflowRun) {
            return ApiResponse::error('not_found', 'Run not found.', 404);
        }
        $steps = RunStep::query()->where('run_id', $run->id)->orderBy('created_at')->orderBy('id')->limit(100)->get();

        return ApiResponse::ok(array_values($steps->map(fn (RunStep $s): array => [
            'id' => $s->id,
            'key' => $s->key,
            'role_key' => $s->role_key,
            'status' => $s->status,
            'attempt' => $s->attempt,
            'awaiting_approval_kind' => $s->awaiting_approval_kind,
            'started_at' => DirectorCards::iso($s->started_at),
            'finished_at' => DirectorCards::iso($s->finished_at),
        ])->all()));
    }

    /** `run_create` (ADR 0013): a W2 run started as the user, through StartWorkflowRun. */
    public function createRun(Request $request, StartWorkflowRun $start): JsonResponse
    {
        return $this->guard(function () use ($request, $start): JsonResponse {
            $context = DirectorToolContext::resolve(AuthenticateCapabilityToken::claims($request), Permission::ControlAi, refuseWhilePaused: true);
            $key = self::idempotencyKey($request);
            /** @var list<string> $allowed */
            $allowed = config('orbit.director.run_definitions');
            $data = $request->validate([
                'definition_key' => ['required', 'string', Rule::in($allowed)],
                'client_id' => ['required', 'uuid'],
                // Only occasion_brief needs a date window; onboarding reads uploads, concepts and script packages work from approved artifacts, a monthly plan defaults to the next month.
                'window' => [$request->input('definition_key') === 'occasion_brief' ? 'required' : 'nullable', 'array:from,to'],
                'window.from' => ['required_with:window', 'date_format:Y-m-d'],
                'window.to' => ['required_with:window', 'date_format:Y-m-d', 'after_or_equal:window.from'],
                'note' => ['nullable', 'string', 'max:1000'],
                'urls' => ['sometimes', 'array', 'max:5'],
                'urls.*' => ['string', 'max:2048'],
            ]);
            $onboarding = $data['definition_key'] === StartOnboarding::DEFINITION;
            if (! $onboarding && isset($data['urls'])) {
                throw ValidationException::withMessages(['urls' => ['Only client_onboarding takes urls.']]);
            }
            $from = isset($data['window']) ? CarbonImmutable::parse((string) $data['window']['from']) : null;
            $to = isset($data['window']) ? CarbonImmutable::parse((string) $data['window']['to']) : null;
            if ($from !== null && $to !== null && $from->diffInDays($to) > 366) {
                throw ValidationException::withMessages(['window.to' => ['The window may span at most 366 days.']]);
            }
            $user = $context->user;
            $turn = $context->turn;
            $trigger = [
                'kind' => 'director',
                'by' => "user:{$user->id}",
                'via' => 'director',
                'turn_id' => $turn->id,
                'window' => $from === null || $to === null ? null : ['from' => $from->toDateString(), 'to' => $to->toDateString()],
                'note' => isset($data['note']) && is_string($data['note']) && $data['note'] !== '' ? $data['note'] : null,
            ];

            return $this->userScope->run($user, function () use ($data, $start, $trigger, $turn, $key, $user, $onboarding): JsonResponse {
                // Visible under the user's own scope before any engine action (L7).
                $client = Client::query()->find(strtolower((string) $data['client_id']));
                if (! $client instanceof Client) {
                    return ApiResponse::error('not_found', 'Client not found.', 404);
                }
                $runKey = "director:{$turn->id}:".hash('sha256', $key);
                try {
                    $run = DB::transaction(function () use ($start, $data, $client, $trigger, $runKey, $user, $turn, $onboarding): ?WorkflowRun {
                        // The turn row lock serializes this turn's run_create calls (L4).
                        app(DatabaseScope::class)->runAsUser($user->id, fn () => DirectorTurn::query()->lockForUpdate()->findOrFail($turn->id));
                        $replay = app(DatabaseScope::class)->runAsOwner(fn (): bool => WorkflowRun::query()->where('idempotency_key', $runKey)->exists());
                        $count = app(DatabaseScope::class)->runAsOwner(fn (): int => WorkflowRun::query()->whereRaw("trigger->>'turn_id' = ?", [$turn->id])->count());
                        if (! $replay && $count >= self::RUNS_PER_TURN) {
                            return null;
                        }

                        if ($onboarding) {
                            /** @var list<string> $urls */
                            $urls = array_values($data['urls'] ?? []);
                            $note = $trigger['note'];

                            return app(StartOnboarding::class)->handle($client, $user, $urls, null, is_string($note) ? $note : null, $runKey, 'director', $turn->id)['run'];
                        }

                        return $start->handle((string) $data['definition_key'], $client, $trigger, $runKey, "user:{$user->id}", $user->id);
                    });
                } catch (ProposalRefused $e) {
                    return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
                } catch (IdempotencyConflict) {
                    return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
                }
                if ($run === null) {
                    return ApiResponse::error('turn_run_limit', 'A Director turn may start at most '.self::RUNS_PER_TURN.' runs.', 409);
                }
                $run = WorkflowRun::query()->findOrFail($run->id);
                $card = $this->cards->issue($user->id, $turn->id, 'run_create', 'run', DirectorCards::runBody($run, 'created'));

                return ApiResponse::ok(['run_id' => $run->id, 'status' => $run->status, 'card' => $card], 201);
            });
        });
    }

    /** `run_stop` (ADR 0013): StopRun as the user, attributed via director. */
    public function stopRun(Request $request, string $run, StopRun $stop): JsonResponse
    {
        return $this->guard(function () use ($request, $run, $stop): JsonResponse {
            $context = DirectorToolContext::resolve(AuthenticateCapabilityToken::claims($request), Permission::ControlAi);
            $key = self::idempotencyKey($request);
            $user = $context->user;
            $turn = $context->turn;

            return $this->userScope->run($user, function () use ($run, $stop, $key, $user, $turn): JsonResponse {
                // Visible under the user's own scope before any engine action (L7).
                if (! WorkflowRun::query()->whereKey(strtolower($run))->exists()) {
                    return ApiResponse::error('not_found', 'Not found.', 404);
                }
                try {
                    // Namespaced per turn, so a Director key never collides with a browser key (L8).
                    $result = $stop->handle(strtolower($run), $user, "director:{$turn->id}:{$key}", ['via' => 'director', 'turn_id' => $turn->id]);
                } catch (RunNotStoppable $e) {
                    return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
                } catch (IdempotencyConflict) {
                    return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
                }
                $model = WorkflowRun::query()->findOrFail($result['run_id']);
                $card = $this->cards->issue($user->id, $turn->id, 'run_stop', 'run', DirectorCards::runBody($model, 'stopped'));

                return ApiResponse::ok($result + ['card' => $card]);
            });
        });
    }

    /** `approval_request`: surfaces an existing pending approval as a card; creates and decides nothing. */
    public function requestApproval(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request): JsonResponse {
            $context = DirectorToolContext::resolve(AuthenticateCapabilityToken::claims($request), Permission::ViewOffice, refuseWhilePaused: true);
            $data = $request->validate(['approval_id' => ['required', 'uuid']]);
            $user = $context->user;
            $turn = $context->turn;

            return $this->userScope->run($user, function () use ($data, $user, $turn): JsonResponse {
                $approval = Approval::query()->find(strtolower((string) $data['approval_id']));
                if (! $approval instanceof Approval) {
                    return ApiResponse::error('not_found', 'Approval not found.', 404);
                }
                if ($approval->approvalStatus() !== ApprovalStatus::Pending) {
                    return ApiResponse::error('approval_not_pending', "This approval is {$approval->status}.", 409);
                }
                $body = DirectorCards::approvalBody($approval, $user);
                $card = $this->cards->issue($user->id, $turn->id, 'approval_request', 'approval', $body);

                return ApiResponse::ok(['approval' => $body['approval'], 'card' => $card]);
            });
        });
    }

    /** `alert_list`: open blockers as alerts until the alerts table exists. */
    public function alerts(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request): JsonResponse {
            $context = DirectorToolContext::resolve(AuthenticateCapabilityToken::claims($request), Permission::ViewOffice);
            $user = $context->user;
            $turn = $context->turn;

            return $this->userScope->run($user, function () use ($user, $turn): JsonResponse {
                $note = 'Open blockers stand in for alerts until the alerts table exists.';
                $blockers = Blocker::query()->whereNull('resolved_at')->latest('created_at')->orderByDesc('id')->limit(50)->get();
                $steps = RunStep::query()->whereIn('id', $blockers->pluck('step_id'))->get()->keyBy('id');
                $alerts = array_values($blockers->map(function (Blocker $b) use ($steps): array {
                    $step = $steps->get($b->step_id);

                    return [
                        'kind' => 'blocker',
                        'id' => $b->id,
                        'reason_code' => $b->reason_code,
                        'run_id' => $b->run_id,
                        'step_id' => $b->step_id,
                        'role_key' => $step instanceof RunStep ? $step->role_key : 'unknown',
                        'client_id' => $b->client_id,
                        'summary' => mb_substr('Step '.($step instanceof RunStep ? $step->key : '?')." blocked ({$b->reason_code})".self::budgetNote($b), 0, 500),
                        'created_at' => DirectorCards::iso($b->created_at),
                    ];
                })->all());
                $card = $this->cards->issue($user->id, $turn->id, 'alert_list', 'alerts', ['alerts' => $alerts, 'note' => $note]);

                return ApiResponse::ok(['source' => 'blockers', 'note' => $note, 'alerts' => $alerts, 'card' => $card]);
            });
        });
    }

    /** Which budget stopped a step: the owner needs to know whether the run, the client's month or the agency's month is spent. */
    private static function budgetNote(Blocker $b): string
    {
        if ($b->reason_code !== 'budget') {
            return '';
        }

        return match ($b->detail['scope'] ?? null) {
            'client_month' => ': monthly client budget exhausted',
            'agency_month' => ': agency monthly budget exhausted',
            'run' => ': run budget exhausted',
            default => '',
        };
    }

    /** @param callable(): JsonResponse $action */
    private function guard(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (TurnRefused $e) {
            return DirectorController::refused($e);
        }
    }

    private static function idempotencyKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }

        return $key;
    }
}
