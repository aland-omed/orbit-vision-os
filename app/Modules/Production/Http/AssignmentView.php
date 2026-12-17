<?php

declare(strict_types=1);

namespace App\Modules\Production\Http;

use App\Modules\Production\Infrastructure\ProductionAssignment;

/** The JSON shape of an assignment row. */
final class AssignmentView
{
    /** @return array<string, mixed> */
    public static function row(ProductionAssignment $a): array
    {
        return [
            'id' => $a->id, 'client_id' => $a->client_id, 'work_item_id' => $a->work_item_id, 'kind' => $a->kind, 'title' => $a->title,
            'assignee_user_id' => $a->assignee_user_id, 'source_assignment_id' => $a->source_assignment_id, 'brief_artifact_id' => $a->brief_artifact_id,
            'effort_hours' => (float) $a->effort_hours, 'scheduled_on' => $a->scheduledOn(), 'due_on' => $a->dueOn(), 'status' => $a->status,
            'proposed_on' => $a->proposedOn(), 'blocker_note' => $a->blocker_note, 'shot_progress' => (object) $a->shot_progress,
        ];
    }
}
