<?php

declare(strict_types=1);

namespace App\Modules\Director\Application;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Director\Domain\DirectorAgent;
use App\Modules\Director\Domain\DirectorBroadcaster;
use App\Modules\Director\Domain\TurnRefused;
use App\Modules\Director\Domain\TurnStatus;
use App\Modules\Director\Infrastructure\DirectorSession;
use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Director\Infrastructure\InterruptDirectorAgentTurn;
use App\Modules\Events\Application\GetDashboardCounters;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Application\BillableExecutionPolicy;
use App\Modules\Policy\Application\CheckBudget;
use App\Modules\Policy\Application\ExecutionReservations;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\BudgetExceeded;
use App\Modules\Shared\Contracts\DirectorTurnStartPayload;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\AgentService\AgentReadiness;
use App\Modules\Workflows\Domain\AgentService\AgentService;
use App\Modules\Workflows\Domain\AgentService\AgentServiceUnavailable;
use App\Modules\Workflows\Domain\AgentService\AgentStartNotAccepted;
use App\Modules\Workflows\Domain\AgentService\AgentStartRejected;
use App\Modules\Workflows\Domain\AgentService\AgentTestMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * `POST /api/v1/director/turns` (docs/API-CONTRACTS.md section A): records the user's turn, then
 * asks the agent service to run it on the user's Director session (resumed by the stored session
 * id, never forked). Without an Anthropic key the turn ends at once in labelled test mode with a
 * system card; nothing is sent and no answer is invented (rule 8). The SDK session id goes only
 * into `director_sessions`.
 *
 * Idempotent on the caller's key, per user: a replay returns the stored turn and calls nothing.
 * One open turn per user; an open turn past its deadline is closed as failed first.
 */
final readonly class StartDirectorTurn
{
    public function __construct(
        private DatabaseScope $scope,
        private AgentService $agent,
        private DirectorAgent $director,
        private IssueCapabilityToken $tokens,
        private DirectorCards $cards,
        private DirectorBroadcaster $broadcaster,
    ) {}

    /**
     * @param  list<array{type: string, id: string}>  $attachments
     * @return array{turn: DirectorTurn, created: bool}
     *
     * @throws IdempotencyConflict
     * @throws TurnRefused
     */
    public function handle(User $user, string $text, array $attachments, string $idempotencyKey): array
    {
        $keyHash = hash('sha256', $idempotencyKey);
        $requestHash = hash('sha256', json_encode([$text, $attachments], JSON_THROW_ON_ERROR));

        [$turn, $created, $expired] = $this->scope->runAsUser($user->id, fn (): array => DB::transaction(function () use ($user, $text, $attachments, $keyHash, $requestHash): array {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ["director:turns:{$user->id}"]);
            $existing = DirectorTurn::query()->where('user_id', $user->id)->where('idempotency_key', $keyHash)->first();
            if ($existing !== null) {
                if (! hash_equals($existing->request_hash, $requestHash)) {
                    throw new IdempotencyConflict('This idempotency key was used for a different turn.');
                }

                return [$existing, false, []];
            }

            $expired = self::expireStale($user);
            $open = DirectorTurn::query()->where('user_id', $user->id)->whereIn('status', TurnStatus::open())->first();
            if ($open !== null) {
                throw new TurnRefused('turn_in_progress', 409, 'A Director turn is still running; interrupt it or wait for it to finish.', ['turn_id' => $open->id]);
            }
            $session = DirectorSession::query()->firstOrCreate(['user_id' => $user->id], ['status' => 'new']);
            $turn = DirectorTurn::query()->create([
                'user_id' => $user->id,
                'director_session_id' => $session->id,
                'idempotency_key' => $keyHash,
                'request_hash' => $requestHash,
                'text' => $text,
                'attachments' => $attachments,
                'status' => TurnStatus::Starting->value,
                'cards' => [],
                'reply_text' => '',
                'last_delta_seq' => 0,
            ]);

            return [$turn, true, $expired];
        }));

        foreach ($expired as $expiredId) {
            InterruptDirectorAgentTurn::dispatch($user->id, $expiredId);
        }
        if (! $created) {
            return ['turn' => $turn, 'created' => false];
        }

        return ['turn' => $this->start($user, $turn), 'created' => true];
    }

    private function start(User $user, DirectorTurn $turn): DirectorTurn
    {
        if (GetDashboardCounters::aiPaused()) {
            return $this->end($user, $turn, TurnStatus::Unavailable, 'ai_paused', 'All AI work is paused, so this message was not sent to the Director. Resume AI work to continue.', false);
        }
        $readiness = $this->agent->readiness();
        if ($readiness === AgentReadiness::TestMode) {
            return $this->end($user, $turn, TurnStatus::TestMode, 'director_not_connected', 'The Director is not connected: the selected execution mode is unavailable or unauthenticated, so this message was not sent to a model. Test mode; nothing was answered.', true);
        }
        if ($readiness === AgentReadiness::Unreachable) {
            return $this->end($user, $turn, TurnStatus::Unavailable, 'agent_unreachable', 'The agent service is not reachable, so this message was not sent. Nothing was answered.', false);
        }

        try {
            app(BillableExecutionPolicy::class)->assertEnabled('anthropic');
            DB::transaction(function () use ($turn): void {
                ExecutionReservations::lockAgency();
                $ceiling = Usd::of((string) config('orbit.director.max_budget_usd'));
                app(CheckBudget::class)->assertAgencyFits($ceiling);
                app(ExecutionReservations::class)->reserveDirector($turn->id, $ceiling);
            });
        } catch (BudgetExceeded) {
            return $this->end($user, $turn, TurnStatus::Unavailable, 'agency_budget', 'The agency monthly spending ceiling would be exceeded. Nothing was sent.', false);
        } catch (InvalidArgumentException) {
            return $this->end($user, $turn, TurnStatus::Unavailable, 'billing_disabled', 'Separately billed execution is disabled or its budget cannot be evaluated. Nothing was sent.', false);
        }

        $deadline = (int) config('orbit.director.deadline_seconds');
        $jwt = $this->tokens->forDirectorTurn($user->id, $turn->id, $deadline);
        try {
            return $this->send($user, $turn, $jwt, $deadline);
        } catch (Throwable $e) {
            // After issuance nothing may leave a live token behind (security review L6).
            Log::error('director turn start failed', ['turn_id' => $turn->id, 'user_id' => $user->id, 'error_class' => $e::class]);
            InterruptDirectorAgentTurn::dispatch($user->id, $turn->id);

            return $this->end($user, $turn, TurnStatus::Failed, 'turn_failed', 'The Director start could not be confirmed. Its spending reservation remains open.', false, false);
        }
    }

    private function send(User $user, DirectorTurn $turn, string $jwt, int $deadline): DirectorTurn
    {
        $session = $this->scope->runAsUser($user->id, fn (): DirectorSession => DirectorSession::query()->findOrFail($turn->director_session_id));
        $payload = new DirectorTurnStartPayload(
            userId: $user->id,
            turnId: $turn->id,
            sessionId: $session->session_id,
            text: $turn->text,
            attachments: $turn->attachments,
            capabilityToken: $jwt,
            model: (string) config('orbit.director.model'),
            effort: (string) config('orbit.director.effort'),
            maxTurns: (int) config('orbit.director.max_turns'),
            maxBudgetUsd: (float) config('orbit.director.max_budget_usd'),
            deadlineSeconds: $deadline,
            streamKey: (string) config('orbit.director.stream_prefix').$user->id,
        );

        try {
            $accepted = $this->director->startTurn($payload, "director:{$turn->id}:start");
        } catch (AgentTestMode $e) {
            $why = match ($e->reason) {
                AgentTestMode::DEPENDENCY_MISSING => 'the agent service is missing '.($e->dependency ?? 'a dependency'),
                AgentTestMode::POLICY_UNAVAILABLE => 'the agent service cannot read the policy state, so its tools would not work',
                default => 'the agent service has no Anthropic API key',
            };

            return $this->end($user, $turn, TurnStatus::TestMode, 'director_not_connected', "The Director is not connected: {$why}, so this message was not sent to a model. Test mode; nothing was answered.", true);
        } catch (AgentStartNotAccepted) {
            return $this->end($user, $turn, TurnStatus::Failed, 'agent_busy', 'The agent service is busy and did not take this message. Nothing was answered; try again.', false);
        } catch (AgentStartRejected $e) {
            Log::warning('director turn refused by the agent service', ['turn_id' => $turn->id, 'user_id' => $user->id, 'status' => $e->status, 'code' => $e->errorCode]);

            return $this->end($user, $turn, TurnStatus::Failed, 'turn_failed', 'The agent service refused this message. Nothing was answered.', false);
        } catch (AgentServiceUnavailable) {
            // The session may have started: stop it, so nothing runs that this turn no longer tracks.
            InterruptDirectorAgentTurn::dispatch($user->id, $turn->id);

            return $this->end($user, $turn, TurnStatus::Failed, 'turn_failed', 'The agent service did not confirm this message. It was stopped; its spending reservation remains open.', false, false);
        }

        $turn = $this->scope->runAsUser($user->id, fn (): DirectorTurn => DB::transaction(function () use ($turn, $accepted): DirectorTurn {
            $locked = DirectorTurn::query()->lockForUpdate()->findOrFail($turn->id);
            DirectorSession::query()->whereKey($locked->director_session_id)->update(['session_id' => $accepted->sessionId, 'status' => 'active', 'last_turn_at' => CarbonImmutable::now()]);
            // Interrupted while the start was in flight: the session id is kept, the turn stays ended.
            if ($locked->turnStatus() === TurnStatus::Starting) {
                $locked->update(['status' => TurnStatus::Running->value, 'started_at' => CarbonImmutable::now()]);
            }

            return $locked->refresh();
        }));
        if ($turn->turnStatus() === TurnStatus::Running) {
            $this->broadcaster->send($user->id, DirectorDeltas::status($turn->id, TurnStatus::Running->value));
        }

        return $turn;
    }

    /** Ends a turn that will get no agent deltas, with one system card saying why. */
    private function end(User $user, DirectorTurn $turn, TurnStatus $status, string $code, string $message, bool $testMode, bool $definitelyNotStarted = true): DirectorTurn
    {
        if ($definitelyNotStarted) {
            app(ExecutionReservations::class)->settleDirector($turn->id, 'not_incurred');
        }
        self::revokeTokens($turn->id);
        $card = $this->cards->issue($user->id, $turn->id, 'laravel', 'system', DirectorCards::systemBody($code, $message, $testMode));
        $error = ['code' => $code, 'message' => $message];
        $turn = $this->scope->runAsUser($user->id, function () use ($turn, $status, $error, $definitelyNotStarted): DirectorTurn {
            DirectorTurn::query()->whereKey($turn->id)->whereIn('status', TurnStatus::open())
                ->update(['status' => $status->value, 'error' => json_encode($error, JSON_THROW_ON_ERROR), 'accounting_status' => $definitelyNotStarted ? 'not_incurred' : 'unknown', 'finished_at' => CarbonImmutable::now()]);

            return DirectorTurn::query()->findOrFail($turn->id);
        });
        $this->broadcaster->send($user->id, DirectorDeltas::card($turn->id, null, $card));
        $this->broadcaster->send($user->id, DirectorDeltas::status($turn->id, $turn->status, $turn->error));

        return $turn;
    }

    /**
     * Open turns past their deadline (plus a minute's grace) are closed as failed: their agent
     * never reported. Runs in the caller's transaction, under the user's scope.
     *
     * @return list<string> ids of the turns closed
     */
    private static function expireStale(User $user): array
    {
        $cutoff = CarbonImmutable::now()->subSeconds((int) config('orbit.director.deadline_seconds') + 60);
        $stale = DirectorTurn::query()->where('user_id', $user->id)->whereIn('status', TurnStatus::open())
            ->where('created_at', '<', $cutoff)->lockForUpdate()->get();
        foreach ($stale as $turn) {
            $turn->update(['status' => TurnStatus::Failed->value, 'finished_at' => CarbonImmutable::now(), 'error' => ['code' => 'deadline_passed', 'message' => 'The turn passed its deadline without an answer.']]);
            self::revokeTokens($turn->id);
        }

        return array_values($stale->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    public static function revokeTokens(string $turnId): void
    {
        app(DatabaseScope::class)->runAsOwner(fn (): int => DB::update(
            'update capability_tokens set revoked_at = ? where director_turn_id = ? and revoked_at is null',
            [CarbonImmutable::now()->utc()->format('Y-m-d H:i:s.u\Z'), $turnId],
        ));
    }
}
