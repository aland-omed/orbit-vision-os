<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Clients\Infrastructure\ClientMember;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;

final class ClientPolicy
{
    public function __construct(private readonly DatabaseScope $scope) {}

    public function viewAny(User $user): bool
    {
        return $user->role_rbac->can(Permission::ManageClients) || $user->role_rbac->can(Permission::ApproveCreative);
    }

    public function view(User $user, Client $client): bool
    {
        if ($user->role_rbac->seesAllClients()) {
            return true;
        }

        // Membership is identity data; read it under owner scope from trusted server code.
        return $this->scope->runAsOwner(fn (): bool => ClientMember::query()
            ->where('user_id', $user->id)
            ->where('client_id', $client->id)
            ->exists());
    }

    public function create(User $user): bool
    {
        return $user->role_rbac->can(Permission::ManageClients);
    }
}
