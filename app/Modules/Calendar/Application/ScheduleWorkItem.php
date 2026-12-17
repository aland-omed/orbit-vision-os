<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Application;

use App\Modules\Calendar\Domain\SchedulingRefused;
use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Calendar\Infrastructure\WorkItemDependency;
use Illuminate\Support\Facades\DB;

/**
 * Schedules, reschedules or unschedules one work item. Every rule runs here, in code, before anything is
 * written: movable status, dependency order in both directions, and the contract limit for `publish` items.
 * Call inside a transaction; it takes the client's calendar lock. Idempotency is the caller's (MemoryWrites).
 */
final readonly class ScheduleWorkItem
{
    public function __construct(private ContractLimits $limits) {}

    /** @throws SchedulingRefused */
    public function handle(string $clientId, string $itemId, ?string $date): WorkItem
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['calendar:'.$clientId]);
        $item = WorkItem::query()->where('client_id', $clientId)->lockForUpdate()->findOrFail($itemId);

        return $this->apply($item, $date);
    }

    /** @throws SchedulingRefused */
    public function apply(WorkItem $item, ?string $date): WorkItem
    {
        if (! in_array($item->status, ['unscheduled', 'scheduled'], true)) {
            throw SchedulingRefused::because('not_movable', ['title' => $item->title, 'status' => $item->status]);
        }
        if ($date === null) {
            $item->update(['status' => 'unscheduled', 'scheduled_on' => null, 'contract_id' => null, 'deliverable_id' => null, 'period_start' => null]);

            return $item->refresh();
        }
        $this->assertDependencyOrder($item, $date);
        $slot = $item->stage === 'publish' ? $this->limits->assertRoom($item->client_id, $item->kind, $date, $item->id) : null;
        $item->update([
            'status' => 'scheduled', 'scheduled_on' => $date,
            'contract_id' => $slot['contract_id'] ?? null, 'deliverable_id' => $slot['deliverable_id'] ?? null, 'period_start' => $slot['period_start'] ?? null,
        ]);

        return $item->refresh();
    }

    /** @throws SchedulingRefused */
    private function assertDependencyOrder(WorkItem $item, string $date): void
    {
        $before = WorkItemDependency::query()->where('item_id', $item->id)->pluck('depends_on_id')->all();
        foreach (WorkItem::query()->whereIn('id', $before)->whereNotNull('scheduled_on')->get() as $other) {
            if ((string) $other->scheduledOn() > $date) {
                throw SchedulingRefused::because('dependency_order', ['direction' => 'after', 'title' => $item->title, 'date' => $date, 'other_title' => $other->title, 'other_date' => (string) $other->scheduledOn(), 'other_id' => $other->id]);
            }
        }
        $after = WorkItemDependency::query()->where('depends_on_id', $item->id)->pluck('item_id')->all();
        foreach (WorkItem::query()->whereIn('id', $after)->whereNotNull('scheduled_on')->get() as $other) {
            if ((string) $other->scheduledOn() < $date) {
                throw SchedulingRefused::because('dependency_order', ['direction' => 'before', 'title' => $item->title, 'date' => $date, 'other_title' => $other->title, 'other_date' => (string) $other->scheduledOn(), 'other_id' => $other->id]);
            }
        }
    }
}
