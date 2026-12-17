<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Application;

use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Calendar\Infrastructure\WorkItemDependency;
use App\Modules\Clients\Application\ContractLedger;
use App\Modules\Clients\Domain\PeriodCalendar;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Clients\Infrastructure\Contract;
use App\Modules\Knowledge\Infrastructure\Occasion;

/** Read model of the calendar: stored items, ledger-based remaining deliverables and registry occasions. */
final readonly class CalendarView
{
    public function __construct(private ContractLedger $ledger) {}

    /** @return array<string, mixed> */
    public function handle(string $clientId, string $from, string $to): array
    {
        $items = WorkItem::query()->where('client_id', $clientId)
            ->where(fn ($q) => $q->where('status', 'unscheduled')->orWhereBetween('scheduled_on', [$from, $to]))
            ->orderBy('scheduled_on')->orderBy('created_at')->orderBy('id')->get();
        $deps = WorkItemDependency::query()->where('client_id', $clientId)->get()->groupBy('item_id');
        [$occasions, $undated] = $this->occasions($from, $to);

        return [
            'from' => $from, 'to' => $to,
            'items' => $items->map(fn (WorkItem $i): array => [
                'id' => $i->id, 'kind' => $i->kind, 'stage' => $i->stage, 'title' => $i->title, 'status' => $i->status,
                'scheduled_on' => $i->scheduledOn(), 'deliverable_id' => $i->deliverable_id, 'period_start' => $i->periodStart(),
                'depends_on' => $deps->get($i->id, collect())->pluck('depends_on_id')->values()->all(), 'notes' => $i->notes,
            ])->values()->all(),
            'remaining' => $this->remaining($clientId, $from, $to),
            'occasions' => $occasions, 'occasions_undated' => $undated,
            'occasions_note' => $occasions === [] && $undated === [] ? 'The occasions registry has no verified entry for this window.' : null,
        ];
    }

    /** @return list<array<string, int|string>> */
    private function remaining(string $clientId, string $from, string $to): array
    {
        $timezone = (string) Client::query()->findOrFail($clientId)->timezone;
        $today = $this->ledger->today($timezone);
        $out = [];
        foreach (Contract::query()->where('client_id', $clientId)->where('status', 'active')->orderBy('starts_on')->get() as $contract) {
            $calendar = $this->ledger->calendar($contract);
            $indexes = [];
            for ($n = 0; $n < PeriodCalendar::MAX_PERIODS; $n++) {
                $start = $calendar->start($n);
                if ($start > $to || $calendar->indexFor($start) === null) {
                    break;
                }
                if ($calendar->endExclusive($n) > $from) {
                    $indexes[] = $n;
                }
            }
            if ($indexes === []) {
                continue;
            }
            $periods = $this->ledger->rollup($contract, $today, max($indexes));
            foreach ($indexes as $n) {
                foreach ($periods[$n]['deliverables'] ?? [] as $row) {
                    $scheduled = WorkItem::query()->where('deliverable_id', $row['deliverable_id'])->where('stage', 'publish')
                        ->where('period_start', $periods[$n]['period_start'])->where('status', '!=', 'cancelled')->count();
                    $out[] = [
                        'contract_id' => $contract->id, 'deliverable_id' => (string) $row['deliverable_id'], 'kind' => (string) $row['kind'],
                        'period_start' => (string) $periods[$n]['period_start'], 'period_end' => (string) $periods[$n]['period_end'],
                        'owed' => (int) $row['owed'], 'carried_out' => (int) $row['carried_out'], 'scheduled' => $scheduled, 'delivered' => (int) $row['delivered'],
                        'left_to_schedule' => max(0, (int) $row['owed'] - (int) $row['carried_out'] - $scheduled),
                    ];
                }
            }
        }

        return $out;
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} */
    private function occasions(string $from, string $to): array
    {
        $dated = [];
        $undated = [];
        $first = (int) substr($from, 0, 4);
        $last = (int) substr($to, 0, 4);
        foreach (Occasion::query()->orderBy('tier')->orderBy('name')->get() as $o) {
            $rule = $o->date_rule;
            $base = ['name' => $o->name, 'tier' => $o->tier, 'requires_announcement' => $o->requires_announcement, 'source_url' => $o->source_url, 'checked_at' => $o->checked_at->format('c')];
            $dates = [];
            if (($rule['kind'] ?? null) === 'fixed') {
                for ($y = $first; $y <= $last; $y++) {
                    if (checkdate((int) $rule['month'], (int) $rule['day'], $y)) {
                        $dates[] = sprintf('%04d-%02d-%02d', $y, (int) $rule['month'], (int) $rule['day']);
                    }
                }
            } elseif (($rule['kind'] ?? null) === 'dated') {
                $dates = array_map('strval', (array) $rule['dates']);
            } else {
                $undated[] = $base;

                continue;
            }
            foreach ($dates as $date) {
                if ($date >= $from && $date <= $to) {
                    $dated[] = ['date' => $date] + $base;
                }
            }
        }
        usort($dated, fn (array $a, array $b): int => [$a['date'], $a['name']] <=> [$b['date'], $b['name']]);

        return [$dated, $undated];
    }
}
