<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Domain\EventIds;
use App\Modules\Workflows\Infrastructure\RunStep;
use Illuminate\Support\Facades\DB;

/**
 * `review.requested` and `review.completed` (docs/PROTOCOLS.md): a Reviewer step that reads another role's output is a
 * review. The request is recorded when that step really starts, the completion when its result is accepted; a
 * step with no upstream step (an owner's question to the Reviewer) is not a review and records neither.
 * Ids derive from the step and its start, so a replay records each fact once.
 */
final class ReviewEvents
{
    public static function requested(RunStep $step): ?EventData
    {
        $maker = self::makerRole($step);
        if ($maker === null) {
            return null;
        }

        return new EventData(
            type: EventType::ReviewRequested,
            actor: 'system',
            summary: mb_substr("Review of {$maker} output started: {$step->key}", 0, 200),
            source: EventSource::Laravel,
            payload: ['review_id' => self::reviewId($step), 'maker_role' => $maker, 'reviewer_role' => $step->role_key],
            runId: $step->run_id,
            stepId: $step->id,
            roleKey: $step->role_key,
            clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
            id: EventIds::for(self::reviewId($step), 'review.requested'),
        );
    }

    /** @param  array<string, mixed>  $output  the step's structured output envelope */
    public static function completed(RunStep $step, array $output): ?EventData
    {
        $maker = self::makerRole($step);
        $inner = is_array($output['output'] ?? null) ? $output['output'] : [];
        $verdict = $inner['verdict'] ?? null;
        if ($maker === null || ! in_array($verdict, ['pass', 'revise', 'block'], true)) {
            return null;
        }
        $findings = is_array($inner['findings'] ?? null) ? count($inner['findings']) : 0;

        return new EventData(
            type: EventType::ReviewCompleted,
            actor: 'system',
            summary: mb_substr("Review of {$maker} output: {$verdict}", 0, 200),
            source: EventSource::Laravel,
            payload: ['review_id' => self::reviewId($step), 'verdict' => $verdict, 'findings_count' => $findings],
            runId: $step->run_id,
            stepId: $step->id,
            roleKey: $step->role_key,
            clientId: $step->client_id === null ? null : ClientId::fromString($step->client_id),
            id: EventIds::for(self::reviewId($step), 'review.completed'),
        );
    }

    private static function reviewId(RunStep $step): string
    {
        return "{$step->id}:{$step->start_count}";
    }

    /** The role of the first upstream step, when this is a Reviewer step that has one. */
    private static function makerRole(RunStep $step): ?string
    {
        if ($step->role_key !== 'reviewer') {
            return null;
        }
        $role = DB::table('run_steps')->whereIn('id', DB::table('step_dependencies')->where('step_id', $step->id)->select('depends_on_step_id'))->orderBy('created_at')->value('role_key');

        return is_string($role) ? $role : null;
    }
}
