<?php

declare(strict_types=1);

namespace App\Modules\Roles\Http;

use App\Modules\Identity\Domain\Permission;
use App\Modules\Roles\Infrastructure\Role;
use App\Modules\Roles\Infrastructure\RolePromptVersion;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Testing\TestingServiceProvider;
use App\Modules\Workflows\Infrastructure\StoredWorkflowDefinition;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** `GET /api/v1/roles` (`view-office`): roles, their prompt versions and the budgets of the steps that use them. */
final class RoleListController
{
    public function index(): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $includeTesting = TestingServiceProvider::enabled(app());

        $versions = RolePromptVersion::query()->orderByDesc('version')->get()->groupBy('role_key');

        /** @var array<string, list<array<string, mixed>>> $budgets */
        $budgets = [];
        foreach (StoredWorkflowDefinition::query()->where('active', true)->orderBy('key')->get() as $stored) {
            if (! $includeTesting && str_starts_with($stored->key, 'testing_')) {
                continue;
            }
            foreach ((array) ($stored->definition['steps'] ?? []) as $step) {
                $limits = (array) ($step['limits'] ?? []);
                $budgets[(string) $step['role']][] = [
                    'definition_key' => $stored->key,
                    'definition_version' => $stored->version,
                    'step_key' => (string) $step['key'],
                    'model' => $step['model'] ?? null,
                    'max_turns' => isset($limits['max_turns']) ? (int) $limits['max_turns'] : null,
                    'max_budget_usd' => $limits['max_budget_usd'] ?? null,
                    'image_budget_usd' => $limits['image_budget_usd'] ?? null,
                ];
            }
        }

        /** @var list<array<string, mixed>> $roles */
        $roles = [];
        foreach (Role::query()->orderBy('department')->orderBy('key')->get() as $role) {
            $own = $versions->get($role->key, collect());
            $roles[] = [
                'key' => $role->key,
                'name' => $role->name,
                'department' => $role->department,
                'kind' => $role->kind,
                'default_model' => $role->default_model,
                'default_effort' => $role->default_effort,
                'active_version' => $own->firstWhere('status', RolePromptVersion::ACTIVE)?->version,
                'versions' => $own->map(fn (RolePromptVersion $v): array => [
                    'version' => $v->version,
                    'label' => $v->label,
                    'status' => $v->status,
                    'activated_at' => ($v->activated_at ?? $v->created_at)?->toIso8601ZuluString('microsecond') ?? '',
                    'retired_at' => $v->retired_at?->toIso8601ZuluString('microsecond'),
                    'checksum' => $v->checksum,
                    'system_prompt' => $v->system_prompt,
                    'tools' => $v->tools,
                    'subagents' => collect($v->agents)->map(fn (array $a, string|int $k): array => ['key' => (string) $k, 'model' => $a['model'] ?? null])->values()->all(),
                ])->values()->all(),
                'budgets' => $budgets[$role->key] ?? [],
            ];
        }

        return ApiResponse::ok(['roles' => $roles]);
    }
}
