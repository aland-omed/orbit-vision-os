<?php

declare(strict_types=1);

namespace App\Modules\Director\Application;

use App\Modules\Costs\Application\RecordCost;
use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Director\Domain\DirectorBroadcaster;
use App\Modules\Director\Domain\DirectorErrors;
use App\Modules\Director\Domain\TurnStatus;
use App\Modules\Director\Infrastructure\DirectorDeltaStream;
use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Application\ExecutionReservations;
use App\Modules\Shared\Contracts\ContractViolation;
use App\Modules\Shared\Contracts\DirectorDeltaPayload;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the per-user Director streams and broadcasts what it can trust (docs/PROTOCOLS.md
 * section 10). Nothing in an entry is believed: the user comes from the stream key, the turn must
 * be that user's and still running (RLS on `user_id` enforces it too), a repeated `seq` is
 * dropped, and a `card` delta must name a card Laravel stored on that turn; the broadcast carries
 * Laravel's stored copy. `done` and `error` end the turn and revoke its token; `done` records the
 * reported cost estimate in the ledger as agency spend.
 *
 * An entry is acknowledged only after it is applied, dropped or dead-lettered. A failure leaves it
 * pending; it is reclaimed after STALE_MS and dead-lettered after MAX_DELIVERIES.
 */
final readonly class ConsumeDirectorDeltas
{
    public const STALE_MS = 60_000;

    public const MAX_DELIVERIES = 5;

    public const REPLY_MAX_CHARS = 200_000;

    /** A `delta` field larger than this is dead-lettered unread (security review L9). */
    public const MAX_FIELD_BYTES = 32_768;

    public function __construct(private DatabaseScope $scope, private DirectorBroadcaster $broadcaster, private RecordCost $costs) {}

    /** @return array{applied: int, dropped: int, dead: int, retry: int} */
    public function handle(DirectorDeltaStream $stream, int $blockMs, int $count = 100): array
    {
        // Users who may hold a Director session (view-office: owner, producer). The users table has
        // no RLS; each user's turns are read only under that user's own scope below.
        $users = User::query()->whereIn('role_rbac', [Role::Owner->value, Role::Producer->value])->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
        $keys = array_values(array_map(fn (string $user): string => $stream->key($user), $users));
        $entries = [];
        foreach ($keys as $key) {
            $stream->ensureGroup($key);
            array_push($entries, ...$stream->claimStale($key, self::STALE_MS, $count));
        }
        array_push($entries, ...$stream->readNew($keys, $count, $blockMs));

        // Per stream and turn in `seq` order, so a batch that holds a gap's filler applies it first
        // (security review L10). Entries that do not parse sort first and are dead-lettered.
        $order = [];
        foreach ($entries as $i => $entry) {
            $raw = $entry['fields']['delta'] ?? '';
            $peek = strlen($raw) <= self::MAX_FIELD_BYTES ? json_decode($raw, true, 16) : null;
            $order[$i] = [$entry['key'], is_array($peek) && is_string($peek['turn_id'] ?? null) ? $peek['turn_id'] : '', is_array($peek) && is_int($peek['seq'] ?? null) ? $peek['seq'] : 0, $i];
        }
        uasort($order, fn (array $a, array $b): int => $a <=> $b);

        $stats = ['applied' => 0, 'dropped' => 0, 'dead' => 0, 'retry' => 0];
        foreach (array_keys($order) as $i) {
            $outcome = $this->one($stream, $entries[$i]);
            $stats[$outcome]++;
        }

        return $stats;
    }

    /**
     * @param  array{key: string, id: string, fields: array<string, string>, deliveries: int}  $entry
     * @return 'applied'|'dropped'|'dead'|'retry'
     */
    private function one(DirectorDeltaStream $stream, array $entry): string
    {
        $user = $stream->userOf($entry['key']);
        if ($user === null) {
            return $this->dead($stream, $entry, 'not a user stream');
        }
        if (strlen($entry['fields']['delta'] ?? '') > self::MAX_FIELD_BYTES) {
            return $this->dead($stream, $entry, 'delta over '.self::MAX_FIELD_BYTES.' bytes');
        }
        try {
            $delta = DirectorDeltaPayload::fromJson($entry['fields']['delta'] ?? '');
        } catch (ContractViolation $e) {
            return $this->dead($stream, $entry, mb_substr($e->getMessage(), 0, 200));
        }

        try {
            [$outcome, $broadcasts] = $this->scope->runAsUser($user, fn (): array => DB::transaction(fn (): array => $this->apply($user, $delta)));
        } catch (Throwable $e) {
            if ($entry['deliveries'] >= self::MAX_DELIVERIES) {
                return $this->dead($stream, $entry, 'failed '.self::MAX_DELIVERIES.' times: '.$e::class);
            }
            Log::warning('director delta not applied; will retry', ['user_id' => $user, 'entry' => $entry['id'], 'error' => $e::class]);

            return 'retry';
        }
        if ($outcome === 'dead_turn') {
            return $this->dead($stream, $entry, 'turn not found');
        }
        if ($outcome === 'dead_card') {
            return $this->dead($stream, $entry, 'unknown card');
        }
        if ($outcome === 'starting') {
            // The turn's start has not committed yet: left pending and re-read; a turn that never
            // leaves `starting` is dead-lettered after the delivery limit.
            if ($entry['deliveries'] >= self::MAX_DELIVERIES) {
                return $this->dead($stream, $entry, 'turn still starting');
            }

            return 'retry';
        }
        if ($outcome === 'gap') {
            // Out of order: left pending until the missing seq arrives; a gap that never fills is
            // dead-lettered after the delivery limit (security review L10).
            if ($entry['deliveries'] >= self::MAX_DELIVERIES) {
                return $this->dead($stream, $entry, 'seq gap');
            }
            Log::warning('director delta out of order; left pending', ['user_id' => $user, 'turn_id' => $delta->turnId, 'seq' => $delta->seq]);

            return 'retry';
        }
        foreach ($broadcasts as $message) {
            $this->broadcaster->send($user, $message);
        }
        $stream->ack($entry['key'], $entry['id']);

        return $outcome === 'applied' ? 'applied' : 'dropped';
    }

    /** @return array{0: 'applied'|'dropped'|'gap'|'starting'|'dead_turn'|'dead_card', 1: list<array<string, mixed>>} */
    private function apply(string $user, DirectorDeltaPayload $delta): array
    {
        $turn = DirectorTurn::query()->where('user_id', $user)->lockForUpdate()->find($delta->turnId);
        if ($turn === null) {
            return ['dead_turn', []];
        }
        if ($turn->turnStatus() === TurnStatus::Starting) {
            // The agent writes deltas right after its start answer, which can overtake Laravel's
            // commit of `running`: left pending like a seq gap and applied once the turn runs.
            return ['starting', []];
        }
        if ($turn->turnStatus() !== TurnStatus::Running) {
            // Ended by an interrupt, a pause or the deadline: the spend it reports is still real
            // (rule 7). Recorded under the same key, no status change, no broadcast (M3).
            if ($delta->result !== null) {
                $this->recordCost($turn, $delta->result);

                return ['applied', []];
            }

            return ['dropped', []];
        }
        if ($delta->seq <= $turn->last_delta_seq) {
            return ['dropped', []]; // a repeat
        }
        if ($delta->seq !== $turn->last_delta_seq + 1) {
            return ['gap', []];
        }

        switch ($delta->type) {
            case 'text':
                $text = (string) $delta->text;
                $turn->update(['reply_text' => mb_substr($turn->reply_text.$text, 0, self::REPLY_MAX_CHARS), 'last_delta_seq' => $delta->seq]);

                return ['applied', DirectorDeltas::text($turn->id, $delta->seq, $text)];
            case 'card':
                $card = null;
                foreach ($turn->cards as $stored) {
                    if (($stored['card_id'] ?? null) === $delta->cardId) {
                        $card = $stored;
                    }
                }
                if ($card === null) {
                    return ['dead_card', []];
                }
                $turn->update(['last_delta_seq' => $delta->seq]);

                return ['applied', [DirectorDeltas::card($turn->id, $delta->seq, $card)]];
            case 'done':
                $result = $delta->result;
                $accounting = $delta->spendKnown ? 'estimated' : 'unknown';
                $turn->update(['status' => TurnStatus::Completed->value, 'result' => $result === null ? null : $result + ['estimate' => true], 'accounting_status' => $accounting, 'finished_at' => CarbonImmutable::now(), 'last_delta_seq' => $delta->seq]);
                StartDirectorTurn::revokeTokens($turn->id);
                if ($result !== null) {
                    $this->recordCost($turn, $result);
                }
                app(ExecutionReservations::class)->settleDirector($turn->id, $accounting);

                return ['applied', [DirectorDeltas::status($turn->id, TurnStatus::Completed->value)]];
            default: // error
                // Laravel's wording for the agent's code; the agent's text is never kept (L11).
                $error = DirectorErrors::for($delta->error['code'] ?? 'turn_failed');
                $turn->update(['status' => TurnStatus::Failed->value, 'error' => $error, 'result' => $delta->result === null ? null : $delta->result + ['estimate' => true], 'finished_at' => CarbonImmutable::now(), 'last_delta_seq' => $delta->seq]);
                StartDirectorTurn::revokeTokens($turn->id);
                if ($delta->result !== null) {
                    $this->recordCost($turn, $delta->result);
                }

                return ['applied', [DirectorDeltas::status($turn->id, TurnStatus::Failed->value, $error)]];
        }
    }

    /**
     * The turn's reported spend as agency spend, labelled an estimate; one row per turn whatever
     * outcome reports it (key `director:<turn_id>`).
     *
     * @param  array{num_turns: int, total_cost_usd_estimate: float, model: string|null, stop_reason: string}  $result
     */
    private function recordCost(DirectorTurn $turn, array $result): void
    {
        $this->costs->handle(new CostEntry(
            provider: 'anthropic',
            model: $result['model'],
            operation: 'director_turn',
            usdEstimate: Usd::of(sprintf('%.6f', $result['total_cost_usd_estimate'])),
            idempotencyKey: "director:{$turn->id}",
        ));
        app(ExecutionReservations::class)->settleDirector($turn->id, 'estimated');
        $turn->update(['accounting_status' => 'estimated']);
    }

    /**
     * @param  array{key: string, id: string, fields: array<string, string>, deliveries: int}  $entry
     * @return 'dead'
     */
    private function dead(DirectorDeltaStream $stream, array $entry, string $reason): string
    {
        Log::warning('director delta dead-lettered', ['stream' => $entry['key'], 'entry' => $entry['id'], 'reason' => $reason]);
        $stream->deadLetter($entry['key'], $entry['id'], $entry['fields'], $reason);
        $stream->ack($entry['key'], $entry['id']);

        return 'dead';
    }
}
