<?php

declare(strict_types=1);

namespace App\Modules\Clients\Domain;

/**
 * Pure integer period math over ledger rows.
 *
 *   owed          = max(0, quantity_per_period + carried_in + adjusted)
 *   remaining     = max(0, owed - delivered - carried_out)
 *   overdelivered = max(0, delivered - owed)
 *
 * `carried_in` is the carried_over quantity recorded in this period; `carried_out` is the carried_over quantity
 * recorded in the next period (units this period handed forward). `planned` and `approved` are reported, not
 * subtracted: delivery is what discharges an obligation, approval is the quality gate on it.
 */
final class LedgerRollup
{
    /**
     * @param  array<string, array{kind: string, quantity_per_period: int}>  $deliverables  keyed by deliverable id
     * @param  iterable<array{deliverable_id: string, period_start: string, entry_type: string, quantity: int}>  $entries
     * @return list<array{period_start: string, period_end: string, deliverables: list<array<string, int|string>>}>
     */
    public static function compute(PeriodCalendar $calendar, array $deliverables, iterable $entries, int $through): array
    {
        $sums = [];
        foreach ($entries as $e) {
            $key = $e['deliverable_id'].'|'.$e['period_start'].'|'.$e['entry_type'];
            $sums[$key] = ($sums[$key] ?? 0) + $e['quantity'];
        }
        $sum = static fn (string $id, string $period, string $type): int => $sums[$id.'|'.$period.'|'.$type] ?? 0;

        $periods = [];
        for ($n = 0; $n <= $through && $n < PeriodCalendar::MAX_PERIODS; $n++) {
            $start = $calendar->start($n);
            $next = $calendar->start($n + 1);
            $rows = [];
            foreach ($deliverables as $id => $d) {
                $carriedIn = $sum($id, $start, 'carried_over');
                $carriedOut = $calendar->indexFor($next) === null ? 0 : $sum($id, $next, 'carried_over');
                $adjusted = $sum($id, $start, 'adjusted');
                $delivered = $sum($id, $start, 'delivered');
                $owed = max(0, $d['quantity_per_period'] + $carriedIn + $adjusted);
                $rows[] = [
                    'deliverable_id' => $id, 'kind' => $d['kind'], 'quantity_per_period' => $d['quantity_per_period'],
                    'carried_in' => $carriedIn, 'adjusted' => $adjusted, 'owed' => $owed,
                    'planned' => $sum($id, $start, 'planned'), 'delivered' => $delivered, 'approved' => $sum($id, $start, 'approved'),
                    'carried_out' => $carriedOut, 'remaining' => max(0, $owed - $delivered - $carriedOut),
                    'overdelivered' => max(0, $delivered - $owed),
                ];
            }
            $periods[] = ['period_start' => $start, 'period_end' => $calendar->endExclusive($n), 'deliverables' => $rows];
        }

        return $periods;
    }
}
