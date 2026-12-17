<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Application;

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Approvals\Infrastructure\DrainProductionContinuations;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Calendar\Application\PlanItems;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\DB;

/** Writes the next internal stage in the approval transaction, never performs model work. */
final readonly class QueueProductionContinuation
{
    public function __construct(private DirectorApprovalPolicy $policy) {}

    /** @param array<mixed> $content */
    public static function validPlan(array $content): bool
    {
        $raw = $content['items'] ?? null;
        $items = PlanItems::from($content);

        return is_array($raw) && count($raw) > 0 && count($raw) <= 60 && count($raw) === count($items)
            && array_filter($items, fn (array $i) => ! in_array($i['kind'], ['reel', 'video', 'post', 'graphic', 'carousel'], true)
                || ! checkdate((int) substr($i['date'], 5, 2), (int) substr($i['date'], 8, 2), (int) substr($i['date'], 0, 4))) === [];
    }

    /** @param list<string> $artifactIds */
    public function handle(Approval $approval, WorkflowRun $run, array $artifactIds): void
    {
        if ($approval->status !== 'approved' || $run->status !== 'completed' || $run->outcome !== 'approved'
            || $run->client_id === null || $approval->created_at === null || ! $this->policy->active($approval->created_at->toISOString())) {
            return;
        }
        $artifacts = Artifact::query()->where('client_id', $run->client_id)->where('run_id', $run->id)->where('approval_id', $approval->id)->where('status', 'approved')->whereIn('id', $artifactIds)->get();
        $expected = match ($run->definition_key) {
            'monthly_plan' => 'strategy', 'concepts' => 'concept', 'script_package' => 'script_package', default => null,
        };
        if ($expected === null || $artifacts->count() !== 1 || $artifacts->first()?->kind !== $expected) {
            return;
        }
        $source = $artifacts->sole();
        if (in_array($run->definition_key, ['concepts', 'script_package'], true)) {
            $origin = DB::table('workflow_continuations')->where('target_run_id', $run->id)->where('client_id', $run->client_id)->where('status', 'started')->first();
            if ($origin === null) {
                return;
            }
            $storedTrigger = json_decode($origin->trigger, true, 512, JSON_THROW_ON_ERROR);
            if (($storedTrigger['production_item'] ?? null) != ($run->trigger['production_item'] ?? null)
                || ($storedTrigger['production_item_key'] ?? null) !== ($run->trigger['production_item_key'] ?? null)
                || ($storedTrigger['source_artifact_id'] ?? null) !== ($run->trigger['source_artifact_id'] ?? null)) {
                return;
            }
        }
        if ($run->definition_key === 'monthly_plan') {
            if ($approval->kind !== 'plan' || ! self::validPlan($source->content)) {
                return;
            }
            foreach (PlanItems::from($source->content) as $item) {
                $this->enqueue($approval, $run, 'concepts', $source, $item, "{$source->id}:{$item['index']}");
            }
        } elseif ($run->definition_key === 'concepts' && $approval->kind === 'concept') {
            // A standalone concept has no plan-item routing contract; leave it standalone.
            $item = $run->trigger['production_item'] ?? null;
            $key = $run->trigger['production_item_key'] ?? null;
            if (is_array($item) && is_string($key) && self::validItem($item)) {
                $this->enqueue($approval, $run, 'script_package', $source, $item, $key);
            }
        } elseif ($run->definition_key === 'script_package' && $approval->kind === 'script') {
            $item = $run->trigger['production_item'] ?? null;
            $key = $run->trigger['production_item_key'] ?? null;
            if (is_array($item) && is_string($key) && self::validItem($item)) {
                $target = match ($item['kind']) {
                    'reel', 'video' => 'production_brief', 'carousel' => 'carousel', default => 'graphic'
                };
                $this->enqueue($approval, $run, $target, $source, $item, $key);
            }
        }
    }

    /** @param array<mixed> $item */
    private static function validItem(array $item): bool
    {
        return is_int($item['index'] ?? null) && is_string($item['title'] ?? null) && is_string($item['date'] ?? null)
            && in_array($item['kind'] ?? null, ['reel', 'video', 'post', 'graphic', 'carousel'], true);
    }

    /** @param array<mixed> $item */
    private function enqueue(Approval $approval, WorkflowRun $run, string $target, Artifact $source, array $item, string $itemKey): void
    {
        $key = "continuation:{$approval->id}:{$itemKey}:{$target}";
        $trigger = [
            'kind' => 'director_continuation', 'policy' => DirectorApprovalPolicy::VERSION,
            'source_approval_id' => $approval->id, 'source_artifact_id' => $source->id,
            'production_item_key' => $itemKey, 'production_item' => $item,
            'window' => $run->trigger['window'] ?? ['from' => $item['date'], 'to' => $item['date']],
            'note' => "Continue only this approved plan item: {$item['title']}. Format: {$item['kind']}; planned date: {$item['date']}. Read approved source artifact {$source->id} exactly; do not select another client's or latest unrelated output. Produce one selected concept/package for this item. Human filming/editing and external decisions remain separate.",
        ];
        if ($target === 'production_brief') {
            $trigger['approved_script_package_artifact_id'] = $source->id;
        }
        DB::table('workflow_continuations')->insertOrIgnore([
            'id' => EventIds::for($key, 'row'), 'client_id' => $run->client_id, 'approval_id' => $approval->id,
            'run_id' => $run->id, 'definition_key' => $target, 'item_key' => $itemKey,
            'trigger' => json_encode($trigger, JSON_THROW_ON_ERROR), 'idempotency_key' => $key,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::afterCommit(fn () => DrainProductionContinuations::dispatch());
    }
}
