<?php

declare(strict_types=1);

namespace App\Modules\Policy\Domain;

/**
 * The runtime tools of docs/TOOL-PERMISSIONS.md ("Scopes by role") and the one capability scope
 * each needs. Tools reach the model as `mcp__orbit__<name>`. Used to check that a role prompt or a
 * subagent names only tools its role may hold, and to keep only the subagents a step token can run.
 */
final class ToolCatalog
{
    public const PREFIX = 'mcp__orbit__';

    /** @var array<string, string> tool name => scope */
    private const TOOLS = [
        'context_read' => 'context:read',
        'graph_read_clients' => 'graph:read',
        'graph_read_runs' => 'graph:read',
        'graph_read_artifacts' => 'graph:read',
        'graph_read_events' => 'graph:read',
        'graph_read_roles' => 'graph:read',
        'graph_read_steps' => 'graph:read',
        'graph_read_approvals' => 'graph:read',
        'knowledge_search' => 'knowledge:read',
        'knowledge_propose_fact' => 'knowledge:propose',
        'knowledge_propose_brand_kit' => 'knowledge:propose',
        'document_read' => 'knowledge:read',
        'originality_check' => 'knowledge:read',
        'artifact_write' => 'artifact:write',
        'artifact_read' => 'artifact:read',
        'run_create' => 'run:create',
        'run_stop' => 'run:stop',
        'approval_request' => 'approval:request',
        'approval_record' => 'approval:record',
        'consult_ask' => 'consult:ask',
        'web_search' => 'web:read',
        'web_fetch' => 'web:read',
        'image_generate' => 'image:generate',
        'image_edit' => 'image:generate',
        'render_compose' => 'render:use',
        'render_preview' => 'render:use',
        'qa_check' => 'qa:run',
        'qa_view' => 'qa:run',
        'qa_review_record' => 'qa:run',
        'template_request_change' => 'template:request',
        'production_assign' => 'production:write',
        'capacity_read' => 'production:write',
        'publish_schedule' => 'publish:schedule',
        'ads_read' => 'ads:read',
        'ads_propose_change' => 'ads:propose',
        'report_read' => 'ads:read',
        'alert_list' => 'ops:read',
        'policy_pause' => 'ops:control',
    ];

    /** The scope a tool needs, from its bare (`web_fetch`) or model-facing (`mcp__orbit__web_fetch`) name. */
    public static function scopeOf(string $tool): ?CapabilityScope
    {
        $name = str_starts_with($tool, self::PREFIX) ? substr($tool, strlen(self::PREFIX)) : $tool;
        $scope = self::TOOLS[$name] ?? null;

        return $scope === null ? null : CapabilityScope::from($scope);
    }

    /**
     * Whether the tool exists and its scope is in the list.
     *
     * @param  list<CapabilityScope>  $scopes
     */
    public static function granted(string $tool, array $scopes): bool
    {
        $scope = self::scopeOf($tool);

        return $scope !== null && in_array($scope, $scopes, true);
    }

    /** @return list<string> bare tool names */
    public static function names(): array
    {
        return array_keys(self::TOOLS);
    }
}
