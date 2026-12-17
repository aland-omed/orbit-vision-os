<?php

declare(strict_types=1);

namespace App\Modules\Policy\Domain;

/**
 * Capability token scopes from docs/TOOL-PERMISSIONS.md. Each internal endpoint requires one.
 */
enum CapabilityScope: string
{
    case ContextRead = 'context:read';
    case GraphRead = 'graph:read';
    case KnowledgeRead = 'knowledge:read';
    case KnowledgePropose = 'knowledge:propose';
    case ArtifactWrite = 'artifact:write';
    case ArtifactRead = 'artifact:read';
    case RunCreate = 'run:create';
    case RunStop = 'run:stop';
    case ApprovalRequest = 'approval:request';
    case ApprovalRecord = 'approval:record';
    case ConsultAsk = 'consult:ask';
    case WebRead = 'web:read';
    case ImageGenerate = 'image:generate';
    case RenderUse = 'render:use';
    case QaRun = 'qa:run';
    case TemplateRequest = 'template:request';
    case ProductionWrite = 'production:write';
    case PublishSchedule = 'publish:schedule';
    case AdsRead = 'ads:read';
    case AdsPropose = 'ads:propose';
    /** `alert_list` (security review L3). */
    case OpsRead = 'ops:read';
    /** `policy_pause`; never granted on a Director turn token. */
    case OpsControl = 'ops:control';
}
