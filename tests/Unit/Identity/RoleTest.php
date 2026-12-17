<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Domain\Role;

// The RBAC table in docs/TOOL-PERMISSIONS.md, row by row.
dataset('matrix', [
    'view office' => [Permission::ViewOffice, [Role::Owner, Role::Producer]],
    'approve creative' => [Permission::ApproveCreative, [Role::Owner, Role::ClientViewer]],
    'approve publish and ads' => [Permission::ApprovePublishAndAds, [Role::Owner]],
    'manage clients' => [Permission::ManageClients, [Role::Owner, Role::Producer]],
    'production dashboards' => [Permission::ProductionDashboards, [Role::Owner, Role::Producer, Role::Videographer, Role::Editor]],
    'upload footage' => [Permission::UploadFootage, [Role::Owner, Role::Producer, Role::Videographer, Role::Editor]],
    'integrations' => [Permission::ManageIntegrations, [Role::Owner]],
    'costs' => [Permission::ViewCosts, [Role::Owner, Role::Producer]],
]);

it('grants each permission to exactly the documented roles', function (Permission $permission, array $roles): void {
    foreach (Role::cases() as $role) {
        expect($role->can($permission))->toBe(in_array($role, $roles, true), "{$role->value} / {$permission->value}");
    }
})->with('matrix');
