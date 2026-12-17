<?php

declare(strict_types=1);

namespace App\Modules\Roles\Domain;

use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\RoleScopes;
use App\Modules\Policy\Domain\ToolCatalog;
use InvalidArgumentException;

/**
 * One version of a role's system prompt and subagent definitions (docs/AGENTS.md, "System prompt
 * structure" and "Subagent definitions, shape"), read from database/roles/prompts/<role>/v<n>.php.
 *
 * Rules: the role is in the capability matrix; `tools` lists the orbit tools the prompt is written
 * for, every one granted by the role's row; subagents use only the documented AgentDefinition
 * fields, name only orbit tools the role's row grants, and run a Claude model with a turn cap.
 */
final readonly class RolePromptDefinition
{
    /** Documented `AgentDefinition` fields (docs/AGENTS.md); nothing else reaches the SDK. */
    public const AGENT_FIELDS = ['description', 'prompt', 'tools', 'model', 'maxTurns', 'effort'];

    public const EFFORTS = ['low', 'medium', 'high'];

    public const MAX_PROMPT_CHARS = 20_000;

    public const MAX_AGENTS = 8;

    /**
     * @param  list<string>  $tools  bare tool names
     * @param  array<string, array<string, mixed>>  $agents  subagent type => AgentDefinition
     */
    public function __construct(
        public string $roleKey,
        public int $version,
        public array $tools,
        public string $systemPrompt,
        public array $agents,
    ) {}

    public function label(): string
    {
        return self::labelFor($this->roleKey, $this->version);
    }

    public static function labelFor(string $roleKey, int $version): string
    {
        return "{$roleKey}@{$version}";
    }

    /** sha256 of the canonical JSON of the stored fields: a loaded version is identified by it. */
    public function checksum(): string
    {
        return hash('sha256', (string) json_encode([
            'role_key' => $this->roleKey,
            'version' => $this->version,
            'tools' => $this->tools,
            'system_prompt' => $this->systemPrompt,
            'agents' => $this->agents,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<mixed>  $data
     *
     * @throws InvalidRolePrompt
     */
    public static function fromArray(array $data, string $source): self
    {
        $fail = fn (string $reason): InvalidRolePrompt => InvalidRolePrompt::because($source, $reason);

        $role = $data['role_key'] ?? null;
        if (! is_string($role)) {
            throw $fail('role_key must be a string');
        }
        try {
            $scopes = RoleScopes::forRole($role);
        } catch (InvalidArgumentException) {
            throw $fail("role {$role} is not in the capability matrix");
        }
        $version = $data['version'] ?? null;
        if (! is_int($version) || $version < 1 || $version > 100_000) {
            throw $fail('version must be a positive integer');
        }
        $extra = array_diff(array_keys($data), ['role_key', 'version', 'tools', 'system_prompt', 'agents']);
        if ($extra !== []) {
            throw $fail('unknown keys: '.implode(', ', $extra));
        }

        $prompt = $data['system_prompt'] ?? null;
        if (! is_string($prompt) || trim($prompt) === '' || mb_strlen($prompt) > self::MAX_PROMPT_CHARS) {
            throw $fail('system_prompt must be 1 to '.self::MAX_PROMPT_CHARS.' characters');
        }

        $tools = $data['tools'] ?? null;
        if (! is_array($tools) || $tools === [] || ! array_is_list($tools)) {
            throw $fail('tools must be a non-empty list');
        }
        $names = [];
        foreach ($tools as $tool) {
            if (! is_string($tool) || ToolCatalog::scopeOf($tool) === null || str_starts_with($tool, ToolCatalog::PREFIX)) {
                throw $fail('tools must be bare tool names from docs/TOOL-PERMISSIONS.md');
            }
            if (! ToolCatalog::granted($tool, $scopes)) {
                throw $fail("tool {$tool} needs a scope outside the {$role} row of the matrix");
            }
            if (in_array($tool, $names, true)) {
                throw $fail("tool {$tool} is listed twice");
            }
            $names[] = $tool;
        }
        if (! in_array('context_read', $names, true)) {
            throw $fail('tools must include context_read');
        }

        $rawAgents = $data['agents'] ?? [];
        if (! is_array($rawAgents) || ($rawAgents !== [] && array_is_list($rawAgents)) || count($rawAgents) > self::MAX_AGENTS) {
            throw $fail('agents must be a map of at most '.self::MAX_AGENTS.' subagents');
        }
        $agents = [];
        foreach ($rawAgents as $type => $agent) {
            if (! is_string($type) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $type) !== 1) {
                throw $fail('subagent types must be snake case');
            }
            $agents[$type] = self::agent($agent, $type, $scopes, $fail);
        }

        return new self($role, $version, $names, $prompt, $agents);
    }

    /**
     * @param  list<CapabilityScope>  $scopes
     * @param  callable(string): InvalidRolePrompt  $fail
     * @return array<string, mixed>
     */
    private static function agent(mixed $agent, string $type, array $scopes, callable $fail): array
    {
        $at = "subagent {$type}";
        if (! is_array($agent) || array_is_list($agent)) {
            throw $fail("{$at} must be an object");
        }
        $extra = array_diff(array_keys($agent), self::AGENT_FIELDS);
        if ($extra !== []) {
            throw $fail("{$at} uses undocumented fields: ".implode(', ', $extra));
        }
        foreach (['description' => 500, 'prompt' => self::MAX_PROMPT_CHARS] as $field => $max) {
            $value = $agent[$field] ?? null;
            if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
                throw $fail("{$at}: {$field} must be 1 to {$max} characters");
            }
        }
        $tools = $agent['tools'] ?? null;
        if (! is_array($tools) || $tools === [] || ! array_is_list($tools)) {
            throw $fail("{$at}: tools must be a non-empty list (an omitted list would inherit every tool)");
        }
        foreach ($tools as $tool) {
            if (! is_string($tool) || ! str_starts_with($tool, ToolCatalog::PREFIX) || preg_match('/^mcp__orbit__[a-z][a-z0-9_]*$/', $tool) !== 1) {
                throw $fail("{$at}: tools must be mcp__orbit__ tool names");
            }
            if (! ToolCatalog::granted($tool, $scopes)) {
                throw $fail("{$at}: tool {$tool} is unknown or outside the role's row of the matrix");
            }
        }
        if (count(array_unique($tools)) !== count($tools)) {
            throw $fail("{$at}: a tool is listed twice");
        }
        $model = $agent['model'] ?? null;
        if (! is_string($model) || preg_match('/^claude-[a-z0-9.-]{1,64}$/', $model) !== 1) {
            throw $fail("{$at}: model must be a Claude model id");
        }
        $turns = $agent['maxTurns'] ?? null;
        if (! is_int($turns) || $turns < 1 || $turns > 50) {
            throw $fail("{$at}: maxTurns must be 1 to 50");
        }
        if (array_key_exists('effort', $agent) && ! in_array($agent['effort'], self::EFFORTS, true)) {
            throw $fail("{$at}: effort must be low, medium or high");
        }

        return $agent;
    }
}
