<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Application;

use App\Modules\Calendar\Domain\SchedulingRefused;
use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Calendar\Infrastructure\WorkItemDependency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Creates a work item, its dependency edges (to existing items of the same client, so no cycle is possible) and schedules it. */
final readonly class CreateWorkItem
{
    public function __construct(private ScheduleWorkItem $schedule) {}

    /**
     * @param  list<string>  $dependsOn
     *
     * @throws SchedulingRefused
     */
    public function handle(string $clientId, string $actor, string $kind, string $stage, string $title, ?string $date, array $dependsOn, ?string $notes = null, ?string $artifactId = null, ?int $index = null): WorkItem
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['calendar:'.$clientId]);
        $dependsOn = array_values(array_unique(array_map('strtolower', $dependsOn)));
        if (WorkItem::query()->where('client_id', $clientId)->whereIn('id', $dependsOn)->count() !== count($dependsOn)) {
            throw ValidationException::withMessages(['depends_on' => 'A dependency does not exist for this client.']);
        }
        $rank = ['shoot' => 0, 'edit' => 1, 'publish' => 2];
        foreach (WorkItem::query()->whereIn('id', $dependsOn)->get() as $dep) {
            if ($rank[$dep->stage] >= $rank[$stage]) {
                throw ValidationException::withMessages(['depends_on' => 'A shoot comes before an edit and an edit before a publish; this dependency runs the wrong way.']);
            }
        }
        $item = WorkItem::query()->create([
            'id' => (string) Str::uuid7(), 'client_id' => $clientId, 'kind' => $kind, 'stage' => $stage, 'title' => $title, 'status' => 'unscheduled',
            'notes' => $notes, 'source_artifact_id' => $artifactId, 'source_index' => $index, 'created_by' => $actor,
        ]);
        foreach ($dependsOn as $id) {
            WorkItemDependency::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $clientId, 'item_id' => $item->id, 'depends_on_id' => $id, 'created_at' => now()]);
        }

        return $date === null ? $item->refresh() : $this->schedule->apply($item, $date);
    }
}
