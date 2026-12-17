<?php

declare(strict_types=1);

use App\Modules\Workflows\Infrastructure\StoredWorkflowDefinition;
use App\Modules\Workflows\Infrastructure\WorkflowRun;

/*
 * Helpers for the p2.engine_full tests: ad-hoc workflow definitions stored like loaded ones, and
 * a step whose output is one string.
 */

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function efStep(string $key, string $role = 'strategist', array $inputFrom = [], array $overrides = []): array
{
    return $overrides + [
        'key' => $key,
        'role' => $role,
        'model' => 'claude-sonnet-5-5',
        'effort' => 'low',
        'input_from' => $inputFrom,
        'scopes' => ['context:read', 'knowledge:read', 'artifact:read', 'consult:ask'],
        'brief' => "Do {$key}.",
        'output_schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['x'], 'properties' => ['x' => ['type' => 'string']]],
        'limits' => ['max_turns' => 5, 'max_budget_usd' => '1.00', 'image_budget_usd' => '0.00', 'deadline_s' => 600],
        'gate' => 'none',
        'parallel_group' => null,
        'retry' => ['max_attempts' => 2],
    ];
}

/**
 * @param  list<array<string, mixed>>  $steps
 * @return array<string, mixed> the stored definition array
 */
function efDefine(string $key, array $steps, string $budget = '20.00'): array
{
    $data = ['key' => $key, 'version' => 1, 'name' => $key, 'budget_usd' => $budget, 'requires_client' => true, 'steps' => $steps];
    asOwner(fn () => StoredWorkflowDefinition::query()->create([
        'key' => $key, 'version' => 1, 'name' => $key, 'definition' => $data, 'checksum' => hash('sha256', $key.json_encode($steps)), 'active' => true,
    ]));

    return $data;
}

function efOutput(string $x = 'done'): array
{
    return rvEnvelope(['x' => $x]);
}

function efRunOf(WorkflowRun $run): WorkflowRun
{
    return asOwner(fn () => WorkflowRun::query()->findOrFail($run->id));
}
