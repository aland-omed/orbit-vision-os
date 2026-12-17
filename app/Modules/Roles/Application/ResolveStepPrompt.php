<?php

declare(strict_types=1);

namespace App\Modules\Roles\Application;

use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\ToolCatalog;
use App\Modules\Roles\Domain\PromptVersionMissing;
use App\Modules\Roles\Domain\StepPrompt;
use App\Modules\Roles\Infrastructure\RolePromptVersion;

/**
 * The prompt a step starts with (p1.roles_v0). A step row without a recorded version gets its
 * role's active version, which the caller stores on the row; a recorded version is reused, so
 * every start, retry, recovery and revise attempt of a step runs the prompt it began with.
 *
 * Subagents: a subagent is sent only when every tool it lists is granted by the step token's
 * scopes. A subagent with part of its tools would be a different agent than the one reviewed, so it
 * is dropped whole (an ask token without `web:read` gets no `source_reader`).
 */
final class ResolveStepPrompt
{
    /**
     * @param  list<CapabilityScope>  $tokenScopes
     *
     * @throws PromptVersionMissing when `$recordedLabel` names no stored version
     */
    public function handle(string $roleKey, ?string $recordedLabel, array $tokenScopes): StepPrompt
    {
        if ($recordedLabel !== null) {
            $version = RolePromptVersion::query()->where('label', $recordedLabel)->where('role_key', $roleKey)->first();
            if ($version === null) {
                throw new PromptVersionMissing("Prompt version {$recordedLabel} is not stored.");
            }
        } else {
            $version = RolePromptVersion::query()->where('role_key', $roleKey)->where('status', RolePromptVersion::ACTIVE)->first();
            if ($version === null) {
                return StepPrompt::none();
            }
        }

        $agents = [];
        foreach ($version->agents as $type => $agent) {
            $tools = is_array($agent['tools'] ?? null) ? $agent['tools'] : [];
            $granted = $tools !== [] && array_reduce($tools, fn (bool $ok, mixed $tool): bool => $ok && is_string($tool) && ToolCatalog::granted($tool, $tokenScopes), true);
            if ($granted) {
                if (is_string($agent['prompt'] ?? null)) {
                    $agent['prompt'] = AgencyIdentity::fill($agent['prompt']);
                }
                $agents[(string) $type] = $agent;
            }
        }

        return new StepPrompt($version->label, AgencyIdentity::fill($version->system_prompt), $agents);
    }
}
