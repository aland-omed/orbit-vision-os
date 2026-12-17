<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Production\Domain\AssignmentRefused;
use App\Modules\Production\Domain\CapacityRefused;
use App\Modules\Production\Domain\ProductionBrief;
use App\Modules\Production\Infrastructure\AssignmentMessage;
use App\Modules\Production\Infrastructure\FootageAsset;
use App\Modules\Production\Infrastructure\ProductionAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What the people on an assignment can do. Every method runs inside the caller's transaction (MemoryWrites),
 * locks the assignment row and checks the state first, so a replay or a race changes nothing twice.
 * Authorization (whose assignment it is) is the controller's; state and content rules are here.
 */
final readonly class AssignmentActions
{
    public function __construct(private CapacityPlanner $planner, private ProductionEvents $events) {}

    public function accept(string $id, User $by): ProductionAssignment
    {
        $a = $this->lock($id, ['assigned']);
        $a->update(['status' => 'accepted']);
        WorkItem::query()->where('id', $a->work_item_id)->whereIn('status', ['scheduled', 'unscheduled'])->update(['status' => 'in_progress']);

        return $this->done($a, $by, 'accepted');
    }

    public function proposeDate(string $id, User $by, string $on, ?string $note): ProductionAssignment
    {
        $a = $this->lock($id, ['assigned', 'accepted', 'blocked', 'in_progress']);
        $a->update(['status' => 'date_proposed', 'proposed_on' => $on]);
        $this->write($a, $by, 'date_proposal', trim("Proposes {$on}. ".($note ?? '')));

        return $this->done($a, $by, 'date_proposed');
    }

    /** @throws CapacityRefused */
    public function confirmDate(string $id, User $by, string $on): ProductionAssignment
    {
        $a = $this->lock($id, ['date_proposed', 'assigned', 'accepted', 'blocked']);
        $person = User::query()->findOrFail($a->assignee_user_id);
        $this->planner->assertRoom($a->assignee_user_id, $person->name, $a->kind, $on, (float) $a->effort_hours, $a->id);
        $a->update(['status' => 'accepted', 'scheduled_on' => $on, 'proposed_on' => null]);

        return $this->done($a, $by, 'date_confirmed');
    }

    /** @param list<string> $grounded footage ids an answer rests on */
    public function message(string $id, User $by, string $kind, string $body, array $grounded): ProductionAssignment
    {
        $a = ProductionAssignment::query()->lockForUpdate()->findOrFail($id);
        if (in_array($a->status, ['cancelled'], true)) {
            throw new AssignmentRefused('invalid_state', 'This assignment is cancelled.', 409);
        }
        $staff = $by->role_rbac->can(Permission::ViewOffice);
        if ($kind === 'answer') {
            if (! $staff) {
                throw new AssignmentRefused('forbidden', 'Only the owner and the producer answer.', 403);
            }
            $known = FootageAsset::query()->where('assignment_id', $a->id)->where('status', 'ingested')->whereIn('id', $grounded)->pluck('id')->all();
            if ($grounded === [] || count($known) !== count(array_unique($grounded))) {
                throw new AssignmentRefused('ungrounded_answer', 'An answer about footage must name ingested footage of this assignment (grounded_on).');
            }
        } elseif ($grounded !== []) {
            throw new AssignmentRefused('invalid_input', 'grounded_on belongs to answers only.');
        }
        if ($kind === 'blocker') {
            $a->update(['status' => 'blocked', 'blocker_note' => $body]);
        }
        $this->write($a, $by, $kind, $body, array_values(array_unique($grounded)));

        return $this->done($a, $by, $kind === 'blocker' ? 'blocked' : 'message');
    }

    public function markShot(string $id, User $by, string $shotId, bool $done): ProductionAssignment
    {
        $a = $this->lock($id, ['accepted', 'in_progress', 'blocked']);
        if ($a->kind !== 'shoot' || $a->brief_artifact_id === null) {
            throw new AssignmentRefused('invalid_state', 'Shots are marked on a shoot that has a brief.', 409);
        }
        $brief = Artifact::query()->find($a->brief_artifact_id);
        if (! $brief instanceof Artifact || ! in_array($shotId, ProductionBrief::shotIds($brief->content), true)) {
            throw new AssignmentRefused('unknown_shot', 'That shot is not in the brief\'s shot list.');
        }
        $progress = $a->shot_progress;
        $progress[$shotId] = $done;
        $a->update(['shot_progress' => $progress, 'status' => 'in_progress', 'blocker_note' => null]);

        return $this->done($a, $by, 'shot_marked');
    }

    /** @param array<string, mixed> $in */
    public function saveWorkspace(string $id, User $by, array $in): ProductionAssignment
    {
        $a = $this->lock($id, ['accepted', 'in_progress', 'blocked']);
        if ($a->kind !== 'edit') {
            throw new AssignmentRefused('invalid_state', 'The workspace belongs to edit assignments.', 409);
        }
        $allowed = $a->source_assignment_id === null ? [] : FootageAsset::query()->where('assignment_id', $a->source_assignment_id)->pluck('id')->all();
        foreach (['outline', 'sequence'] as $list) {
            foreach ((array) ($in[$list] ?? []) as $i => $row) {
                $fid = is_array($row) ? ($row['footage_id'] ?? null) : null;
                if ($fid !== null && ! in_array($fid, $allowed, true)) {
                    throw new AssignmentRefused('unknown_footage', "{$list}[{$i}] names footage that is not part of this edit's source shoot.");
                }
            }
        }
        $a->update(['workspace' => array_replace($a->workspace, array_intersect_key($in, array_flip(['outline', 'sequence', 'subtitles', 'music_direction']))), 'status' => 'in_progress']);

        return $this->done($a, $by, 'workspace');
    }

    public function submit(string $id, User $by): ProductionAssignment
    {
        $a = $this->lock($id, ['accepted', 'in_progress']);
        if ($a->kind === 'shoot' && ! FootageAsset::query()->where('assignment_id', $a->id)->where('status', 'ingested')->exists()) {
            throw new AssignmentRefused('nothing_to_submit', 'Upload footage that ingests before submitting the shoot.', 409);
        }
        if ($a->kind === 'edit' && (array) ($a->workspace['sequence'] ?? []) === []) {
            throw new AssignmentRefused('nothing_to_submit', 'Build the sequence before submitting the cut.', 409);
        }
        $a->update(['status' => 'submitted', 'submitted_at' => CarbonImmutable::now()]);
        $this->events->record(EventType::AssignmentCompleted, 'user:'.$by->id, "Submitted {$a->kind}: {$a->title}", $a->client_id,
            ['assignment_id' => $a->id, 'human_role' => $by->role_rbac->value], null, null, null, "assignment:{$a->id}");

        return $this->done($a, $by, 'submitted');
    }

    /** @param list<array{label: string, start_ms?: int|null, end_ms?: int|null}> $tags */
    public function tag(FootageAsset $footage, array $tags): FootageAsset
    {
        $footage->update(['scene_tags' => array_map(fn (array $t): array => ['label' => $t['label'], 'start_ms' => $t['start_ms'] ?? null, 'end_ms' => $t['end_ms'] ?? null, 'source' => 'person'], $tags)]);

        return $footage->refresh();
    }

    /** @param list<string> $allowed */
    private function lock(string $id, array $allowed): ProductionAssignment
    {
        $a = ProductionAssignment::query()->lockForUpdate()->findOrFail($id);
        if (! in_array($a->status, $allowed, true)) {
            throw new AssignmentRefused('invalid_state', "This assignment is {$a->status}; that is not possible now.", 409);
        }

        return $a;
    }

    /** @param list<string> $grounded */
    private function write(ProductionAssignment $a, User $by, string $kind, string $body, array $grounded = []): void
    {
        AssignmentMessage::query()->create([
            'id' => (string) Str::uuid7(), 'client_id' => $a->client_id, 'assignment_id' => $a->id, 'author_user_id' => $by->id,
            'author_role' => $by->role_rbac->value, 'kind' => $kind, 'body' => $body, 'grounded_on' => $grounded,
        ]);
    }

    private function done(ProductionAssignment $a, User $by, string $action): ProductionAssignment
    {
        $this->events->record(EventType::ProductionUpdated, 'user:'.$by->id, "Assignment {$action}: {$a->title}", $a->client_id, ['assignment_id' => $a->id, 'action' => $action]);

        return $a->refresh();
    }
}
