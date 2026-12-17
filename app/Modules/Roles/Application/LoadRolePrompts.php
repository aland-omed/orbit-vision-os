<?php

declare(strict_types=1);

namespace App\Modules\Roles\Application;

use App\Modules\Policy\Domain\RoleScopes;
use App\Modules\Roles\Domain\InvalidRolePrompt;
use App\Modules\Roles\Domain\RolePromptDefinition;
use App\Modules\Roles\Infrastructure\Role;
use App\Modules\Roles\Infrastructure\RolePromptVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

/**
 * Loads database/roles/roles.php into `roles` and database/roles/prompts/<role>/v<n>.php into
 * `role_prompt_versions` (p1.roles_v0). Every file is validated before anything is written. A
 * stored version never changes: a file whose content differs from its loaded version is refused
 * (add a version instead). The highest version of a role is the active one; older ones are
 * retired. Safe to run twice. Runs under owner scope (the seeder and the command set it).
 */
final readonly class LoadRolePrompts
{
    public const KINDS = ['claude', 'codex'];

    /** @return array{roles: list<string>, loaded: list<string>, unchanged: list<string>, active: list<string>} */
    public function handle(?string $directory = null): array
    {
        $directory = rtrim($directory ?? database_path('roles'), '/');
        $roles = $this->parseRoles("{$directory}/roles.php");
        $prompts = $this->parsePrompts("{$directory}/prompts", array_column($roles, 'key'));

        return DB::transaction(function () use ($roles, $prompts): array {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['role-prompts:load']);
            $now = CarbonImmutable::now();
            foreach ($roles as $role) {
                Role::query()->updateOrCreate(['key' => $role['key']], $role);
            }

            $report = ['roles' => array_column($roles, 'key'), 'loaded' => [], 'unchanged' => [], 'active' => []];
            $byRole = [];
            foreach ($prompts as $definition) {
                $existing = RolePromptVersion::query()->where('role_key', $definition->roleKey)->where('version', $definition->version)->first();
                if ($existing !== null) {
                    if (! hash_equals($existing->checksum, $definition->checksum())) {
                        throw InvalidRolePrompt::because($definition->label(), 'this version is already stored with different content; add a new version');
                    }
                    $report['unchanged'][] = $definition->label();
                } else {
                    $byRole[$definition->roleKey][] = $definition;
                }
            }

            foreach (array_unique(array_map(fn (RolePromptDefinition $d): string => $d->roleKey, $prompts)) as $roleKey) {
                $stored = (int) RolePromptVersion::query()->where('role_key', $roleKey)->max('version');
                $new = $byRole[$roleKey] ?? [];
                $target = max([$stored, ...array_map(fn (RolePromptDefinition $d): int => $d->version, $new)]);
                // Retire first: one active version per role (partial unique index).
                RolePromptVersion::query()->where('role_key', $roleKey)->where('status', RolePromptVersion::ACTIVE)->where('version', '<>', $target)
                    ->update(['status' => RolePromptVersion::RETIRED, 'retired_at' => $now, 'updated_at' => $now]);
                foreach ($new as $definition) {
                    $active = $definition->version === $target;
                    DB::table('role_prompt_versions')->insert([
                        'id' => (string) Str::uuid7(),
                        'role_key' => $definition->roleKey,
                        'version' => $definition->version,
                        'label' => $definition->label(),
                        'system_prompt' => $definition->systemPrompt,
                        // An empty map must stay a JSON object.
                        'agents' => json_encode($definition->agents === [] ? new stdClass : $definition->agents, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        'tools' => json_encode($definition->tools, JSON_THROW_ON_ERROR),
                        'checksum' => $definition->checksum(),
                        'status' => $active ? RolePromptVersion::ACTIVE : RolePromptVersion::RETIRED,
                        'activated_at' => $active ? $now : null,
                        'retired_at' => $active ? null : $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $report['loaded'][] = $definition->label();
                }
                $report['active'][] = RolePromptDefinition::labelFor($roleKey, $target);
            }

            return $report;
        });
    }

    /** @return list<array{key: string, name: string, department: string, kind: string, default_model: string|null, default_effort: string|null}> */
    private function parseRoles(string $file): array
    {
        if (! is_file($file)) {
            throw InvalidRolePrompt::because('roles.php', 'the role catalog file is missing');
        }
        $data = require $file;
        if (! is_array($data) || ! array_is_list($data) || $data === []) {
            throw InvalidRolePrompt::because('roles.php', 'must return a non-empty list');
        }
        $roles = [];
        foreach ($data as $i => $row) {
            if (! is_array($row)) {
                throw InvalidRolePrompt::because('roles.php', "entry {$i} must be an array");
            }
            $key = $row['key'] ?? null;
            $kind = $row['kind'] ?? null;
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1 || in_array($key, array_column($roles, 'key'), true)) {
                throw InvalidRolePrompt::because('roles.php', "entry {$i} needs a unique snake case key");
            }
            if (! in_array($kind, self::KINDS, true)) {
                throw InvalidRolePrompt::because('roles.php', "{$key}: kind must be claude or codex");
            }
            if ($kind === 'claude') {
                try {
                    RoleScopes::forRole($key);
                } catch (InvalidArgumentException) {
                    throw InvalidRolePrompt::because('roles.php', "{$key} is not in the capability matrix");
                }
            }
            foreach (['name', 'department'] as $field) {
                if (! is_string($row[$field] ?? null) || $row[$field] === '' || mb_strlen($row[$field]) > 120) {
                    throw InvalidRolePrompt::because('roles.php', "{$key}: {$field} must be 1 to 120 characters");
                }
            }
            $model = $row['default_model'] ?? null;
            $effort = $row['default_effort'] ?? null;
            if ($kind === 'claude' && (! is_string($model) || preg_match('/^claude-[a-z0-9.-]{1,64}$/', $model) !== 1 || ! in_array($effort, RolePromptDefinition::EFFORTS, true))) {
                throw InvalidRolePrompt::because('roles.php', "{$key}: a Claude role needs a Claude default_model and an effort");
            }
            $roles[] = [
                'key' => $key,
                'name' => (string) $row['name'],
                'department' => (string) $row['department'],
                'kind' => (string) $kind,
                'default_model' => is_string($model) ? $model : null,
                'default_effort' => is_string($effort) ? $effort : null,
            ];
        }

        return $roles;
    }

    /**
     * @param  list<string>  $roleKeys
     * @return list<RolePromptDefinition>
     */
    private function parsePrompts(string $directory, array $roleKeys): array
    {
        $files = glob("{$directory}/*/v*.php") ?: [];
        sort($files);
        $definitions = [];
        foreach ($files as $file) {
            $source = basename(dirname($file)).'/'.basename($file);
            $data = require $file;
            if (! is_array($data)) {
                throw InvalidRolePrompt::because($source, 'must return an array');
            }
            $definition = RolePromptDefinition::fromArray($data, $source);
            if (basename(dirname($file)) !== $definition->roleKey || basename($file) !== "v{$definition->version}.php") {
                throw InvalidRolePrompt::because($source, 'the path must be prompts/<role_key>/v<version>.php');
            }
            if (! in_array($definition->roleKey, $roleKeys, true)) {
                throw InvalidRolePrompt::because($source, 'the role is not in roles.php');
            }
            $definitions[] = $definition;
        }

        return $definitions;
    }
}
