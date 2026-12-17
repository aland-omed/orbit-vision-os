<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

/**
 * The runtime roles the office shows: name and department from `config('orbit.roles')`, default
 * model from docs/AGENTS.md. Persisted role definitions (p1.roles_v0) replace both sources.
 */
final class RoleCatalog
{
    /** @return array<string, string> */
    public static function models(): array
    {
        $models = [];
        foreach (config('orbit.roles') as $role) {
            $models[$role['key']] = $role['default_model'] ?? 'codex';
        }

        return $models;
    }

    /** Prefix of the one-step "Ask this role" definitions in database/workflows/ask. */
    public const ASK_PREFIX = WorkflowDefinition::ASK_PREFIX;

    /** @return array{key: string, name: string, department: string, model: string}|null */
    public static function find(string $key): ?array
    {
        /** @var list<array{key: string, name: string, department: string, default_model: string|null}> $roles */
        $roles = config('orbit.roles');
        foreach ($roles as $role) {
            if ($role['key'] === $key) {
                return [
                    'key' => $role['key'],
                    'name' => $role['name'],
                    'department' => $role['department'],
                    'model' => $role['default_model'] ?? 'codex',
                ];
            }
        }

        return null;
    }

    public static function askDefinitionKey(string $roleKey): string
    {
        return self::ASK_PREFIX.$roleKey;
    }

    /**
     * Why a role has no "Ask this role" definition by design, or null when it should have one.
     * The Director is asked in its own long-lived session (docs/AGENTS.md), never a step session.
     *
     * @return array{0: AskUnavailableReason, 1: string}|null
     */
    public static function askExcluded(string $roleKey): ?array
    {
        return match ($roleKey) {
            'director' => [AskUnavailableReason::DirectorSession, 'Ask the Director in the Director chat; it keeps one long-lived session.'],
            'template_studio' => [AskUnavailableReason::CodexRole, 'Template Studio runs Codex template tasks and does not answer questions.'],
            default => null,
        };
    }
}
