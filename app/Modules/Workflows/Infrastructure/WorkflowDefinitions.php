<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Infrastructure;

use App\Modules\Costs\Domain\Usd;
use App\Modules\Workflows\Domain\RoleCatalog;
use App\Modules\Workflows\Domain\StepDefinition;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use InvalidArgumentException;

/**
 * Reads loaded definitions. Definitions are agency configuration (no RLS) and immutable per
 * version, so parsed versions are kept for the life of the instance.
 */
final class WorkflowDefinitions
{
    public const CONSULT_MAX_TURNS = 3;

    /** @var array<string, WorkflowDefinition> */
    private array $parsed = [];

    public function find(string $key, int $version): WorkflowDefinition
    {
        $cacheKey = "{$key}@{$version}";
        if (! isset($this->parsed[$cacheKey])) {
            $row = StoredWorkflowDefinition::query()->where('key', $key)->where('version', $version)->first();
            if ($row === null) {
                throw new InvalidArgumentException("Workflow definition {$key} v{$version} is not loaded.");
            }
            // The loaded version is authoritative; limits that depend on the environment (the
            // token TTL) were checked at load and are checked again when a step starts, never on
            // read, so a config change cannot roll back a completion (review M5).
            $this->parsed[$cacheKey] = WorkflowDefinition::fromArray($row->definition, null);
        }

        return $this->parsed[$cacheKey];
    }

    public function latestActive(string $key): WorkflowDefinition
    {
        $version = StoredWorkflowDefinition::query()->where('key', $key)->where('active', true)->max('version');
        if (! is_int($version)) {
            throw new InvalidArgumentException("No active workflow definition {$key}; run php artisan orbit:workflows:load.");
        }

        return $this->find($key, $version);
    }

    /**
     * The definition step a run step follows. A consulted child step (p2.engine_full) follows the
     * `answer` step of its role's ask definition, bounded to CONSULT_MAX_TURNS turns and its own
     * budget (`orbit.consult_budget_usd`).
     */
    public function stepFor(RunStep $step): StepDefinition
    {
        if ($step->consultation_id !== null) {
            return $this->consultationStep($step->role_key);
        }
        $run = WorkflowRun::query()->findOrFail($step->run_id);

        return $this->find($run->definition_key, $run->definition_version)->step($step->key);
    }

    public function consultationStep(string $toRole): StepDefinition
    {
        $ask = $this->latestActive(RoleCatalog::askDefinitionKey($toRole))->steps[0];

        return new StepDefinition(
            key: $ask->key,
            role: $ask->role,
            model: $ask->model,
            effort: $ask->effort,
            inputFrom: [],
            brief: $ask->brief,
            outputSchema: $ask->outputSchema,
            maxTurns: self::CONSULT_MAX_TURNS,
            maxBudgetUsd: Usd::of((string) config('orbit.consult_budget_usd')),
            imageBudgetUsd: Usd::zero(),
            deadlineSeconds: $ask->deadlineSeconds,
            gate: 'none',
            parallelGroup: null,
            maxAttempts: 1,
            scopes: $ask->scopes,
        );
    }

    /** A step's wall-clock limit must end before its capability token expires. */
    public static function maxDeadlineSeconds(): int
    {
        return (int) config('orbit.capability_ttl_seconds');
    }
}
