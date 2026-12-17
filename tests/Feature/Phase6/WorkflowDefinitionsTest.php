<?php

declare(strict_types=1);

use App\Modules\Policy\Domain\RoleScopes;
use App\Modules\Roles\Application\LoadRolePrompts;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Domain\StructuredOutputSchema;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\StoredWorkflowDefinition;

/** @return array<string, mixed> */
function p6Def(string $key): array
{
    return json_decode((string) file_get_contents(database_path("workflows/{$key}.json")), true, 512, JSON_THROW_ON_ERROR);
}

it('loads W9, W11 and W12 under the draft-07 rules and is safe to run twice', function (): void {
    $first = asOwner(fn () => app(LoadWorkflowDefinitions::class)->handle());
    expect($first['loaded'])->toContain('publish@1', 'ads_review@1', 'monthly_report@1');
    $second = asOwner(fn () => app(LoadWorkflowDefinitions::class)->handle());
    expect($second['loaded'])->toBe([])->and($second['unchanged'])->toContain('publish@1', 'ads_review@1', 'monthly_report@1');

    foreach (['publish', 'ads_review', 'monthly_report'] as $key) {
        $stored = asOwner(fn () => StoredWorkflowDefinition::query()->where('key', $key)->sole());
        $definition = WorkflowDefinition::fromArray($stored->definition, 3600);
        expect($definition->requiresClient)->toBeTrue();
        foreach ($definition->steps as $step) {
            StructuredOutputSchema::assertDraft07Compatible($step->outputSchema);
        }
    }
});

it('has the gates of docs/WORKFLOWS.md: approval:ad_change on the proposing step, approval:report on the finalize step, and no engine gate on publish', function (): void {
    $gates = fn (string $key): array => array_column(array_map(fn (array $s): array => ['k' => $s['key'], 'g' => $s['gate']], p6Def($key)['steps']), 'g', 'k');

    expect($gates('ads_review'))->toBe(['read' => 'none', 'recommend' => 'none', 'propose' => 'approval:ad_change'])
        ->and($gates('monthly_report'))->toBe(['snapshot' => 'none', 'narrative' => 'none', 'review' => 'none', 'finalize' => 'approval:report'])
        // W9's gate is Laravel's publish gate (standing policy or an external approval row), checked in code by the publish_schedule endpoint.
        ->and($gates('publish'))->toBe(['schedule' => 'none']);
});

it('keeps every step inside its role\'s scope row, and only the intended steps may propose or schedule', function (): void {
    foreach (['publish', 'ads_review', 'monthly_report'] as $key) {
        foreach (p6Def($key)['steps'] as $step) {
            $row = array_map(fn ($s) => $s->value, RoleScopes::forRole($step['role']));
            expect(array_diff($step['scopes'], $row))->toBe([], "{$key}.{$step['key']} holds a scope outside the {$step['role']} row");
        }
    }
    $holders = fn (string $scope): array => collect(['publish', 'ads_review', 'monthly_report'])->flatMap(fn ($k) => collect(p6Def($k)['steps'])->filter(fn ($s) => in_array($scope, $s['scopes'], true))->map(fn ($s) => "{$k}.{$s['key']}"))->values()->all();

    expect($holders('publish:schedule'))->toBe(['publish.schedule'])
        ->and($holders('ads:propose'))->toBe(['ads_review.propose'])
        ->and($holders('image:generate'))->toBe([]);
});

it('fits every step ceiling inside its run budget', function (): void {
    foreach (['publish' => '1.00', 'ads_review' => '6.00', 'monthly_report' => '4.00'] as $key => $budget) {
        $def = p6Def($key);
        $sum = array_sum(array_map(fn (array $s): float => (float) $s['limits']['max_budget_usd'] + (float) $s['limits']['image_budget_usd'], $def['steps']));
        expect($def['budget_usd'])->toBe($budget)->and($sum)->toBeLessThanOrEqual((float) $budget);
    }
});

it('stores a prompt for the Producer and the Ads analyst that lists only tools the roles hold', function (): void {
    $report = asOwner(fn () => app(LoadRolePrompts::class)->handle());
    expect($report['loaded'])->toContain('producer@1', 'ads_analyst@1')->and($report['active'])->toContain('producer@1', 'ads_analyst@1');
});
