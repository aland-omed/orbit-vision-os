<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Application;

use App\Modules\Calendar\Domain\SchedulingRefused;
use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Clients\Application\ContractLedger;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Clients\Infrastructure\Contract;
use App\Modules\Clients\Infrastructure\ContractDeliverable;

/**
 * What the contract allows on a date, from the ledger rollup. A period allows `owed - carried_out` units of a
 * deliverable; every non-cancelled `publish` work item in that period counts as one (docs/SCHEMA.md "p4.calendar").
 */
final readonly class ContractLimits
{
    public function __construct(private ContractLedger $ledger) {}

    /**
     * @return array{contract_id: string, deliverable_id: string, period_start: string, period_end: string, limit: int, owed: int, carried_out: int, delivered: int}
     *
     * @throws SchedulingRefused
     */
    public function resolve(string $clientId, string $kind, string $date): array
    {
        $timezone = (string) Client::query()->findOrFail($clientId)->timezone;
        $covering = [];
        foreach (Contract::query()->where('client_id', $clientId)->where('status', 'active')->orderBy('starts_on')->get() as $contract) {
            $index = $this->ledger->calendar($contract)->indexFor($date);
            if ($index === null) {
                continue;
            }
            $covering[] = $contract;
            $deliverable = ContractDeliverable::query()->where('contract_id', $contract->id)->where('kind', $kind)->first();
            if ($deliverable === null) {
                continue;
            }
            $period = $this->ledger->rollup($contract, $this->ledger->today($timezone), $index)[$index] ?? null;
            foreach ($period['deliverables'] ?? [] as $row) {
                if ($row['deliverable_id'] === $deliverable->id) {
                    return [
                        'contract_id' => $contract->id, 'deliverable_id' => $deliverable->id,
                        'period_start' => (string) $period['period_start'], 'period_end' => (string) $period['period_end'],
                        'limit' => max(0, (int) $row['owed'] - (int) $row['carried_out']), 'owed' => (int) $row['owed'],
                        'carried_out' => (int) $row['carried_out'], 'delivered' => (int) $row['delivered'],
                    ];
                }
            }
        }
        throw $covering === []
            ? SchedulingRefused::because('outside_contract', ['date' => $date])
            : SchedulingRefused::because('no_deliverable', ['date' => $date, 'kind' => $kind]);
    }

    /**
     * The contract terms a planner works within for a window: each active contract's deliverable kinds (the exact
     * `kind` a plan item must use) and, per contract period overlapping the window, how many of each are still free.
     *
     * @return list<array{title: string, starts_on: string, ends_on: string|null, period_unit: string, deliverables: list<array{kind: string, quantity_per_period: int}>, periods: list<array{period_start: string, period_end: string, kinds: list<array{kind: string, limit: int, scheduled: int, available: int}>}>}>
     */
    public function terms(string $clientId, string $from, string $to): array
    {
        $out = [];
        foreach (Contract::query()->where('client_id', $clientId)->where('status', 'active')->orderBy('starts_on')->get() as $contract) {
            $calendar = $this->ledger->calendar($contract);
            $deliverables = ContractDeliverable::query()->where('contract_id', $contract->id)->orderBy('kind')->get();
            $periods = [];
            $seen = [];
            for ($day = $from; $day <= $to; $day = date('Y-m-d', (int) strtotime($day.' +1 day'))) {
                $index = $calendar->indexFor($day);
                if ($index === null || isset($seen[$index])) {
                    continue;
                }
                $seen[$index] = true;
                $kinds = [];
                foreach ($deliverables as $d) {
                    try {
                        $slot = $this->resolve($clientId, $d->kind, $day);
                    } catch (SchedulingRefused) {
                        continue;
                    }
                    $scheduled = $this->scheduled($slot['deliverable_id'], $slot['period_start']);
                    $kinds[] = ['kind' => $d->kind, 'limit' => $slot['limit'], 'scheduled' => $scheduled, 'available' => max(0, $slot['limit'] - $scheduled)];
                }
                $periods[] = ['period_start' => $calendar->start($index), 'period_end' => date('Y-m-d', (int) strtotime($calendar->endExclusive($index).' -1 day')), 'kinds' => $kinds];
            }
            if ($periods === []) {
                continue;
            }
            $out[] = [
                'title' => $contract->title, 'starts_on' => (string) $contract->getRawOriginal('starts_on'),
                'ends_on' => $contract->getRawOriginal('ends_on') === null ? null : (string) $contract->getRawOriginal('ends_on'), 'period_unit' => $contract->period_unit,
                'deliverables' => array_values($deliverables->map(fn (ContractDeliverable $d): array => ['kind' => (string) $d->kind, 'quantity_per_period' => (int) $d->quantity_per_period])->all()),
                'periods' => $periods,
            ];
        }

        return $out;
    }

    public function scheduled(string $deliverableId, string $periodStart, ?string $excludeItem = null): int
    {
        return WorkItem::query()->where('deliverable_id', $deliverableId)->where('stage', 'publish')->where('period_start', $periodStart)
            ->where('status', '!=', 'cancelled')->when($excludeItem !== null, fn ($q) => $q->where('id', '!=', $excludeItem))->count();
    }

    /**
     * @return array{contract_id: string, deliverable_id: string, period_start: string}
     *
     * @throws SchedulingRefused when the period has no room for one more unit
     */
    public function assertRoom(string $clientId, string $kind, string $date, ?string $excludeItem = null, int $alsoPlanned = 0): array
    {
        $slot = $this->resolve($clientId, $kind, $date);
        $scheduled = $this->scheduled($slot['deliverable_id'], $slot['period_start'], $excludeItem) + $alsoPlanned;
        if ($scheduled + 1 > $slot['limit']) {
            throw SchedulingRefused::because('contract_limit', ['kind' => $kind, 'limit' => $slot['limit'], 'scheduled' => $scheduled, 'period_start' => $slot['period_start']]);
        }

        return ['contract_id' => $slot['contract_id'], 'deliverable_id' => $slot['deliverable_id'], 'period_start' => $slot['period_start']];
    }
}
