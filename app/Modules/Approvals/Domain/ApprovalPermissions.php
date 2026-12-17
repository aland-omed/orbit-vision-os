<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Domain;

use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Domain\Role;

/**
 * Who may decide an internal workflow gate (docs/TOOL-PERMISSIONS.md, human roles): the kind's
 * approve permission plus `view-office`, because these gates are decided by agency staff. Client
 * approvals are a separate stage that arrives with the portal (p4).
 */
final class ApprovalPermissions
{
    public static function forKind(string $kind): Permission
    {
        // Facts and brand kits are client memory: the owner decides them, as `control-ai` holders do (p2.onboarding).
        if (in_array($kind, ['facts', 'brand_kit'], true)) {
            return Permission::ControlAi;
        }

        return in_array($kind, ['publish', 'ad_change'], true) ? Permission::ApprovePublishAndAds : Permission::ApproveCreative;
    }

    public static function canDecide(Role $role, string $kind): bool
    {
        return $role->can(self::forKind($kind)) && $role->can(Permission::ViewOffice);
    }
}
