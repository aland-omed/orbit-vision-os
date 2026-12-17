<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Application;

use App\Modules\Workflows\Domain\WorkflowDefinition;

/**
 * The SQL conditions every agent panel query shares: the role, the client focus, and leaving out
 * runs of `testing_*` definitions unless they are included. Values are bound; only constants are inlined.
 */
final readonly class RolePanelFilter
{
    public function __construct(public string $roleKey, public ?string $clientId, public bool $includeTesting) {}

    /**
     * Steps of this role: `$step` aliases `run_steps`, `$run` its `workflow_runs` row.
     *
     * @return array{0: string, 1: list<string>}
     */
    public function steps(string $step, string $run): array
    {
        [$where, $bindings] = $this->runs($step, $run);

        return ["{$step}.role_key = ? and {$where}", [$this->roleKey, ...$bindings]];
    }

    /**
     * Rows of runs in focus: `$row` is any table with `client_id`, `$run` the `workflow_runs` row.
     *
     * @return array{0: string, 1: list<string>}
     */
    public function runs(string $row, string $run): array
    {
        $where = ['true'];
        $bindings = [];
        if ($this->clientId !== null) {
            $where[] = "{$row}.client_id = ?";
            $bindings[] = $this->clientId;
        }
        if (! $this->includeTesting) {
            // The prefix length is a constant; the prefix itself is bound.
            $where[] = "left({$run}.definition_key, ".strlen(WorkflowDefinition::TESTING_PREFIX).') <> ?';
            $bindings[] = WorkflowDefinition::TESTING_PREFIX;
        }

        return [implode(' and ', $where), $bindings];
    }
}
