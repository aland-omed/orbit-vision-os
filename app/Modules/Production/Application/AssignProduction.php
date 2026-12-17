<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Production\Domain\AssignmentRefused;
use App\Modules\Production\Domain\CapacityRefused;
use App\Modules\Production\Domain\ProductionBrief;
use App\Modules\Production\Infrastructure\ProductionAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates one assignment of a shoot or edit work item to a person, inside the caller's transaction. Every rule
 * runs here before anything is written: stage and client of the work item, the person's role, the brief,
 * one live assignment per item, an edit not before its shoot, and the planner's capacity. The assignee's
 * lock serializes bookings, so two assignments cannot both take the last free hours.
 */
final readonly class AssignProduction
{
    public function __construct(private CapacityPlanner $planner, private ProductionEvents $events) {}

    /**
     * @param  array{work_item_id: string, assignee_user_id: string, shoot_days?: float|int|string|null, edit_hours?: float|int|string|null, scheduled_on: string, due_on?: string|null, brief_artifact_id?: string|null, source_assignment_id?: string|null}  $in
     *
     * @throws AssignmentRefused
     * @throws CapacityRefused
     */
    public function handle(string $clientId, string $actor, array $in, ?string $runId = null, ?string $stepId = null, ?string $roleKey = null): ProductionAssignment
    {
        $item = WorkItem::query()->where('client_id', $clientId)->find($in['work_item_id']);
        if (! $item instanceof WorkItem) {
            throw new AssignmentRefused('assignment_refused', 'That work item does not exist for this client.');
        }
        if ($item->stage === 'publish') {
            throw new AssignmentRefused('assignment_refused', 'Only shoot and edit items are assigned to people.');
        }
        if (in_array($item->status, ['done', 'cancelled'], true)) {
            throw new AssignmentRefused('assignment_refused', "\"{$item->title}\" is {$item->status} and cannot be assigned.");
        }
        $kind = $item->stage;
        $hours = $kind === 'shoot' ? (float) ($in['shoot_days'] ?? 0) * CapacityPlanner::SHOOT_DAY_HOURS : (float) ($in['edit_hours'] ?? 0);
        if ($hours <= 0 || $hours > 80 || ($kind === 'shoot' && isset($in['edit_hours'])) || ($kind === 'edit' && isset($in['shoot_days']))) {
            throw new AssignmentRefused('assignment_refused', $kind === 'shoot' ? 'A shoot is booked in shoot_days (0.5 to 10).' : 'An edit is booked in edit_hours (0.5 to 80).');
        }
        $assignee = User::query()->find($in['assignee_user_id']);
        $needed = $kind === 'shoot' ? Role::Videographer : Role::Editor;
        if (! $assignee instanceof User || $assignee->role_rbac !== $needed) {
            throw new AssignmentRefused('assignment_refused', "A {$kind} goes to a {$needed->value}.");
        }
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['production:'.$assignee->id]);

        if (ProductionAssignment::query()->where('work_item_id', $item->id)->where('status', '<>', 'cancelled')->exists()) {
            throw new AssignmentRefused('assignment_refused', "\"{$item->title}\" already has an assignment.", 409);
        }
        $briefId = $in['brief_artifact_id'] ?? null;
        if ($briefId !== null) {
            $brief = Artifact::query()->where('client_id', $clientId)->find($briefId);
            $content = $brief instanceof Artifact ? $brief->content : [];
            if (! $brief instanceof Artifact || $brief->kind !== 'production_brief' || ProductionBrief::problem($content) !== null) {
                throw new AssignmentRefused('assignment_refused', 'brief_artifact_id must be a valid production_brief artifact of this client.');
            }
        }
        $sourceId = $in['source_assignment_id'] ?? null;
        if ($sourceId !== null) {
            $source = ProductionAssignment::query()->where('client_id', $clientId)->find($sourceId);
            if ($kind !== 'edit' || ! $source instanceof ProductionAssignment || $source->kind !== 'shoot') {
                throw new AssignmentRefused('assignment_refused', 'source_assignment_id must be a shoot assignment of this client, and only an edit follows a shoot.');
            }
            if ($in['scheduled_on'] < $source->scheduledOn()) {
                throw new AssignmentRefused('assignment_refused', "The edit cannot start before its shoot on {$source->scheduledOn()}.");
            }
        }
        $this->planner->assertRoom($assignee->id, $assignee->name, $kind, $in['scheduled_on'], $hours);

        $assignment = ProductionAssignment::query()->create([
            'id' => (string) Str::uuid7(), 'client_id' => $clientId, 'work_item_id' => $item->id, 'kind' => $kind, 'assignee_user_id' => $assignee->id,
            'source_assignment_id' => $sourceId, 'brief_artifact_id' => $briefId, 'title' => $item->title, 'effort_hours' => $hours,
            'scheduled_on' => $in['scheduled_on'], 'due_on' => $in['due_on'] ?? null, 'status' => 'assigned', 'created_by' => $actor,
        ]);
        $this->events->record(EventType::ProductionAssigned, $actor, "Assigned {$kind}: {$item->title}", $clientId,
            ['assignment_id' => $assignment->id, 'kind' => $kind, 'assignee_user_id' => $assignee->id, 'scheduled_on' => $in['scheduled_on']],
            $runId, $stepId, $roleKey, "assignment:{$assignment->id}");
        // The brief goes from the Producer's desk to the person's station (the office reads this one).
        $this->events->record(EventType::AssignmentCreated, $actor, "Brief for {$kind} sent to {$assignee->name}: {$item->title}", $clientId,
            ['assignment_id' => $assignment->id, 'human_role' => $assignee->role_rbac->value], $runId, $stepId, $roleKey, "assignment:{$assignment->id}");

        return $assignment->refresh();
    }
}
