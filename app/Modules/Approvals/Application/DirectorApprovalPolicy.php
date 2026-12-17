<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Application;

use App\Modules\Approvals\Domain\ApprovalRefused;
use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Calendar\Application\PlanChecks;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Creative\Infrastructure\QaReview;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Contracts\PreApprovalCheck;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;

/** Owner standing grant; immutable output and typed code gates are authoritative. */
final readonly class DirectorApprovalPolicy
{
    public const VERSION = 'internal-creative-v1';

    private const KINDS = ['monthly_plan' => ['plan', 'strategy'], 'concepts' => ['concept', 'concept'], 'script_package' => ['script', 'script_package'], 'graphic' => ['graphic', 'graphic'], 'carousel' => ['graphic', 'carousel']];

    public function active(?string $createdAt = null): bool
    {
        $grant = SystemFlag::query()->find('director_autonomy')?->value;

        return ($grant['enabled'] ?? false) === true && ($grant['policy'] ?? null) === self::VERSION
            && is_string($grant['effective_from'] ?? null)
            && ($createdAt === null || CarbonImmutable::parse($createdAt)->greaterThanOrEqualTo(CarbonImmutable::parse($grant['effective_from'])));
    }

    public function unpaused(Client $client): bool
    {
        return $client->status === 'active' && $client->ai_paused_at === null
            && (SystemFlag::query()->find('ai_paused')?->value['paused'] ?? false) !== true;
    }

    /** Caller holds owner scope. Expensive QA runs before the decision transaction only. */
    public function assertEligible(Approval $approval, bool $checkQa = true): void
    {
        $refuse = static fn () => throw new ApprovalRefused('human_required', 409, 'This approval needs a person or has not passed the Director policy checks.');
        $run = WorkflowRun::query()->findOrFail($approval->run_id);
        $client = $run->client_id === null ? null : Client::query()->find($run->client_id);
        $kind = self::KINDS[$run->definition_key] ?? null;
        if ($approval->created_at === null || ! $this->active($approval->created_at->toISOString()) || $approval->status !== 'pending'
            || $client === null || ! $this->unpaused($client) || $kind === null || $kind[0] !== $approval->kind
            || $run->status !== 'awaiting_approval') {
            $refuse();
        }
        $artifacts = Artifact::query()->where('approval_id', $approval->id)->where('client_id', $run->client_id)->where('status', 'pending_approval')->get();
        if ($artifacts->isEmpty() || $artifacts->contains(fn (Artifact $a) => $a->kind !== $kind[1])) {
            $refuse();
        }
        if (RunStep::query()->where('run_id', $run->id)->whereNotNull('consultation_id')->whereIn('status', ['pending', 'queued', 'running', 'blocked'])->exists()) {
            $refuse();
        }
        $steps = RunStep::query()->where('run_id', $run->id)->whereNull('consultation_id')->orderByDesc('attempt')->get()->unique('key');
        $review = $steps->first(fn (RunStep $s) => $s->role_key === 'reviewer');
        if ($review === null || $review->status !== 'completed' || ($review->output['output']['verdict'] ?? null) !== 'pass'
            || ($review->output['output']['needs_native_review'] ?? null) !== false
            || array_filter($review->output['output']['findings'] ?? [], fn (array $f) => ($f['severity'] ?? null) === 'high') !== []) {
            $refuse();
        }
        foreach ($artifacts as $artifact) {
            if ($approval->kind === 'graphic') {
                $specIds = $artifact->content['design_spec_artifact_ids'] ?? null;
                if (! is_array($specIds) || $specIds === []) {
                    $refuse();
                }
                $reviewedSpecIds = [];
                foreach (app(WorkflowDefinitions::class)->stepFor($review)->inputFrom as $inputKey) {
                    $input = $steps->first(fn (RunStep $s) => $s->key === $inputKey);
                    $spec = $input?->output['output']['design_spec_artifact_id'] ?? null;
                    if (! is_string($spec)) {
                        $refuse();
                    }
                    $reviewedSpecIds[] = $spec;
                }
                if (array_values($specIds) !== $reviewedSpecIds) {
                    $refuse();
                }
                foreach ($specIds as $specId) {
                    $qaReview = QaReview::query()->where('client_id', $run->client_id)->where('run_id', $run->id)
                        ->where('step_id', $review->id)->where('artifact_version_id', $specId)->orderByDesc('created_at')->first();
                    if ($qaReview === null || $qaReview->verdict !== 'pass' || $qaReview->needs_native_review || ! $qaReview->pixels_seen) {
                        $refuse();
                    }
                }
            } else {
                $reviewedId = $review->output['output']['artifact_id'] ?? null;
                $reviewed = is_string($reviewedId) ? Artifact::query()->where('client_id', $run->client_id)->where('run_id', $run->id)->find($reviewedId) : null;
                if ($reviewed === null || $reviewed->lineage_id !== $artifact->lineage_id || $reviewed->content_hash !== $artifact->content_hash) {
                    $refuse();
                }
            }
        }
        foreach ($steps as $step) {
            if ($step->status !== 'completed' || ($step->output['open_questions'] ?? null) !== [] || self::humanFlag($step->output ?? [])) {
                $refuse();
            }
        }
        foreach ($artifacts as $artifact) {
            if (self::humanFlag($artifact->content)) {
                $refuse();
            }
        }
        if ($run->definition_key === 'monthly_plan') {
            // Recompute; model-provided "checks" are never trusted.
            $plan = $artifacts->sole();
            $checks = app(PlanChecks::class)->evaluate($client->id, $plan->content);
            $rows = $checks['contract']['items'];
            if ($rows === [] || array_filter($rows, fn (array $row) => $row['status'] !== 'fits') !== [] || ! QueueProductionContinuation::validPlan($plan->content)) {
                $refuse();
            }
        }
        if ($checkQa && $approval->kind === 'graphic' && ! (app(PreApprovalCheck::class)->evaluate($approval->step_id, $approval->kind)?->passed() ?? false)) {
            $refuse();
        }
    }

    /** @param array<mixed> $value */
    private static function humanFlag(array $value): bool
    {
        foreach ($value as $key => $entry) {
            if (in_array($key, ['native_review_needed', 'needs_native_review', 'requires_human_review', 'needs_human_review', 'human_review_required'], true) && $entry !== false && ! ($key === 'native_review_needed' && $entry === [])) {
                return true;
            }
            if ($key === 'open_questions' && $entry !== []) {
                return true;
            }
            if (is_array($entry) && self::humanFlag($entry)) {
                return true;
            }
        }

        return false;
    }
}
