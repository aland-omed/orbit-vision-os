<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Application;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Calendar\Domain\SchedulingRefused;
use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;

/**
 * An approved `monthly_plan` becomes work items. Idempotent per (artifact, plan index, stage): a repeat creates
 * nothing. An item the scheduling rules refuse is still created, `unscheduled`, with the refusal in its notes, so the
 * owner sees what did not fit instead of a silent gap. Call inside the approval's transaction, under owner scope.
 */
final readonly class CreateWorkItemsFromPlan
{
    public function __construct(private CreateWorkItem $create, private ScheduleWorkItem $schedule) {}

    /**
     * @param  list<string>  $artifactIds
     * @return int items created
     */
    public function handle(array $artifactIds, string $actor): int
    {
        $created = 0;
        foreach (Artifact::query()->whereIn('id', $artifactIds)->where('kind', 'strategy')->orderBy('created_at')->get() as $artifact) {
            $content = $artifact->content;
            if (! self::isMonthlyPlan($artifact)) {
                continue;
            }
            foreach (PlanItems::from($content) as $item) {
                $stages = in_array($item['kind'], PlanItems::FILMED, true) ? ['shoot', 'edit', 'publish'] : ['publish'];
                $previous = null;
                foreach ($stages as $stage) {
                    if (WorkItem::query()->where('source_artifact_id', $artifact->id)->where('source_index', $item['index'])->where('stage', $stage)->exists()) {
                        $previous = (string) WorkItem::query()->where('source_artifact_id', $artifact->id)->where('source_index', $item['index'])->where('stage', $stage)->value('id');

                        continue;
                    }
                    $title = count($stages) > 1 ? ucfirst($stage).': '.$item['title'] : $item['title'];
                    $made = $this->make($artifact, $actor, $item, $stage, $title, $previous);
                    $previous = $made->id;
                    $created++;
                }
            }
        }

        return $created;
    }

    /**
     * A monthly plan is known from the run that wrote it (a `monthly_plan` run's plan or finalize step), not only from a
     * `type` the model may leave out; a plan written elsewhere still counts when it says `type: monthly_plan`.
     */
    public static function isMonthlyPlan(Artifact $artifact): bool
    {
        if (($artifact->content['type'] ?? null) === 'monthly_plan') {
            return true;
        }
        $run = WorkflowRun::query()->find($artifact->run_id);
        $step = RunStep::query()->find($artifact->step_id);

        return $run !== null && $run->definition_key === 'monthly_plan' && $step !== null && in_array($step->key, ['plan', 'finalize'], true);
    }

    /** @param array{index: int, date: string, kind: string, title: string} $item */
    private function make(Artifact $artifact, string $actor, array $item, string $stage, string $title, ?string $previous): WorkItem
    {
        $deps = $previous === null ? [] : [$previous];
        $date = $stage === 'publish' ? $item['date'] : null;
        $row = $this->create->handle($artifact->client_id, $actor, $item['kind'], $stage, $title, null, $deps, null, $artifact->id, $item['index']);
        if ($date === null) {
            return $row;
        }
        try {
            return $this->schedule->apply($row, $date);
        } catch (SchedulingRefused $e) {
            $row->update(['notes' => mb_substr('Not scheduled: '.$e->getMessage(), 0, 1000)]);

            return $row->refresh();
        }
    }
}
