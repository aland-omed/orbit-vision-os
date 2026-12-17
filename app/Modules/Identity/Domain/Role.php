<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * `users.role_rbac`. Row-scoped variants of a permission ("own assignments", "own client items")
 * are granted here and narrowed by the policy for the subject.
 */
enum Role: string
{
    case Owner = 'owner';
    case Producer = 'producer';
    case Videographer = 'videographer';
    case Editor = 'editor';
    case ClientViewer = 'client_viewer';

    /** @return list<Permission> */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => Permission::cases(),
            self::Producer => [
                Permission::ViewOffice,
                Permission::ManageClients,
                Permission::ProductionDashboards,
                Permission::UploadFootage,
                Permission::ViewCosts,
            ],
            self::Videographer, self::Editor => [
                Permission::ProductionDashboards,
                Permission::UploadFootage,
            ],
            self::ClientViewer => [
                Permission::ApproveCreative,
            ],
        };
    }

    public function can(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /** Owner and producer act across all clients; other roles see only what they are assigned. */
    public function seesAllClients(): bool
    {
        return $this === self::Owner || $this === self::Producer;
    }
}
