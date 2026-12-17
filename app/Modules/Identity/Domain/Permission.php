<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * Human permissions from the RBAC table in docs/TOOL-PERMISSIONS.md. Each case is a Gate ability.
 */
enum Permission: string
{
    case ViewOffice = 'view-office';
    case ApproveCreative = 'approve-creative';
    case ApprovePublishAndAds = 'approve-publish-ads';
    case ManageClients = 'manage-clients';
    case ProductionDashboards = 'production-dashboards';
    case UploadFootage = 'upload-footage';
    case ManageIntegrations = 'manage-integrations';
    case ViewCosts = 'view-costs';
    case ControlAi = 'control-ai';
}
