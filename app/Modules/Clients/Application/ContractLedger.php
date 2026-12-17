<?php

declare(strict_types=1);

namespace App\Modules\Clients\Application;

use App\Modules\Clients\Domain\LedgerRollup;
use App\Modules\Clients\Domain\PeriodCalendar;
use App\Modules\Clients\Infrastructure\Contract;
use App\Modules\Clients\Infrastructure\ContractDeliverable;
use App\Modules\Clients\Infrastructure\LedgerEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Records deliverable ledger entries and computes period rollups. Call `record` inside a transaction. */
final class ContractLedger
{
    public function calendar(Contract $contract): PeriodCalendar
    {
        return new PeriodCalendar((string) $contract->getRawOriginal('starts_on'), $contract->getRawOriginal('ends_on') === null ? null : (string) $contract->getRawOriginal('ends_on'));
    }

    public function today(string $timezone): string
    {
        return CarbonImmutable::now($timezone)->format('Y-m-d');
    }

    /**
     * @return list<array{period_start: string, period_end: string, deliverables: list<array<string, int|string>>}>
     */
    public function rollup(Contract $contract, string $today, ?int $upTo = null): array
    {
        $calendar = $this->calendar($contract);
        $through = $upTo ?? $calendar->currentIndex($today);
        if ($through === null) {
            return [];
        }

        return LedgerRollup::compute($calendar, $this->deliverables($contract), $this->sums($contract), $through);
    }

    public function record(Contract $contract, ContractDeliverable $deliverable, string $actor, string $on, string $type, int $quantity, string $reason, string $idempotencyKey, string $requestHash, string $today): LedgerEntry
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['ledger:'.$contract->id]);
        if (! in_array($contract->status, ['active', 'ended'], true)) {
            throw ValidationException::withMessages(['contract' => 'Entries can only be recorded on an active or ended contract.']);
        }
        $calendar = $this->calendar($contract);
        $index = $calendar->indexFor($on);
        if ($index === null) {
            throw ValidationException::withMessages(['on' => 'That date falls outside the contract.']);
        }
        if ($type !== 'planned' && $type !== 'adjusted' && $on > $today) {
            throw ValidationException::withMessages(['on' => 'Only planned entries and adjustments can be dated in the future.']);
        }
        $periods = $this->rollup($contract, $today, $index);
        $current = $this->row($periods[$index] ?? null, $deliverable->id);
        $previous = $index > 0 ? $this->row($periods[$index - 1] ?? null, $deliverable->id) : null;

        if ($type === 'approved' && $quantity > $current['delivered'] - $current['approved']) {
            throw ValidationException::withMessages(['quantity' => 'Approved units cannot exceed delivered units in the period.']);
        }
        if ($type === 'carried_over') {
            if ($previous === null) {
                throw ValidationException::withMessages(['entry_type' => 'The first period has no previous period to carry over from.']);
            }
            if ($quantity > $previous['remaining']) {
                throw ValidationException::withMessages(['quantity' => 'Cannot carry over more than the previous period still has remaining.']);
            }
        }
        if ($type === 'adjusted' && $current['quantity_per_period'] + $current['carried_in'] + $current['adjusted'] + $quantity < 0) {
            throw ValidationException::withMessages(['quantity' => 'The adjustment would make the period owe a negative amount.']);
        }

        return LedgerEntry::query()->create([
            'id' => (string) Str::uuid7(), 'client_id' => $contract->client_id, 'contract_id' => $contract->id, 'deliverable_id' => $deliverable->id,
            'period_start' => $calendar->start($index), 'occurred_on' => $on, 'entry_type' => $type, 'quantity' => $quantity, 'reason' => trim($reason),
            'idempotency_key' => $idempotencyKey, 'request_hash' => $requestHash, 'created_by' => $actor, 'created_at' => now(),
        ])->refresh();
    }

    /**
     * @param  array{period_start: string, period_end: string, deliverables: list<array<string, int|string>>}|null  $period
     * @return array<string, int>
     */
    private function row(?array $period, string $deliverableId): array
    {
        foreach ($period['deliverables'] ?? [] as $row) {
            if ($row['deliverable_id'] === $deliverableId) {
                return array_map('intval', array_diff_key($row, ['deliverable_id' => 1, 'kind' => 1]));
            }
        }

        return ['quantity_per_period' => 0, 'carried_in' => 0, 'adjusted' => 0, 'owed' => 0, 'planned' => 0, 'delivered' => 0, 'approved' => 0, 'carried_out' => 0, 'remaining' => 0, 'overdelivered' => 0];
    }

    /** @return array<string, array{kind: string, quantity_per_period: int}> */
    private function deliverables(Contract $contract): array
    {
        $out = [];
        foreach (ContractDeliverable::query()->where('contract_id', $contract->id)->orderBy('kind')->get() as $d) {
            $out[$d->id] = ['kind' => (string) $d->kind, 'quantity_per_period' => (int) $d->quantity_per_period];
        }

        return $out;
    }

    /** @return list<array{deliverable_id: string, period_start: string, entry_type: string, quantity: int}> */
    private function sums(Contract $contract): array
    {
        $rows = [];
        foreach (DB::table('deliverable_ledger')->where('contract_id', $contract->id)
            ->selectRaw('deliverable_id, period_start::text as period_start, entry_type, sum(quantity)::bigint as quantity')
            ->groupBy('deliverable_id', 'period_start', 'entry_type')->get() as $r) {
            $rows[] = ['deliverable_id' => (string) $r->deliverable_id, 'period_start' => (string) $r->period_start, 'entry_type' => (string) $r->entry_type, 'quantity' => (int) $r->quantity];
        }

        return $rows;
    }
}
