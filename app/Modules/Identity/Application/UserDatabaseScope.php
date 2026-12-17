<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Clients\Infrastructure\ClientMember;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Closure;

/**
 * The database scope a user's role allows, with `app.user_id` set to the user: owner and producer
 * see every client; a client viewer sees their member client; videographer and editor see no
 * client rows until assignments exist (Phase 4). Used for the user's own requests
 * (ScopeDatabaseForUser) and for Director write tools acting as the user (ADR 0013), so both get
 * exactly the same row visibility.
 */
final readonly class UserDatabaseScope
{
    public function __construct(private DatabaseScope $scope) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(User $user, Closure $callback): mixed
    {
        return $this->scope->runAsUser($user->id, function () use ($user, $callback): mixed {
            if ($user->role_rbac->seesAllClients()) {
                return $this->scope->runAsOwner($callback);
            }

            // Phase 0: a client viewer belongs to one client (docs/DECISIONS.md).
            $clientId = $this->scope->runAsOwner(fn (): ?string => ClientMember::query()
                ->where('user_id', $user->id)
                ->orderBy('created_at')
                ->value('client_id'));

            return is_string($clientId)
                ? $this->scope->runAsClient(ClientId::fromString($clientId), $callback)
                : $callback();
        });
    }
}
