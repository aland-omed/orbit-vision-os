<?php

declare(strict_types=1);

namespace App\Modules\Director\Application;

use App\Modules\Director\Domain\TurnRefused;
use App\Modules\Director\Domain\TurnStatus;
use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Events\Application\GetDashboardCounters;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Support\Facades\Gate;

/**
 * Who a Director tool call acts for (ADR 0013). Only a per-turn Director token has a context: its
 * bound user, re-loaded from `users`, and its turn, which must still be running. A write tool
 * passes the permission it needs; it is checked against that user's own RBAC with the same Gate
 * abilities the browser uses, never against the token. The prompt is never consulted.
 */
final readonly class DirectorToolContext
{
    private function __construct(public User $user, public DirectorTurn $turn) {}

    /**
     * @param  bool  $refuseWhilePaused  true for tools that start or surface work (run_create,
     *                                   approval_request); run_stop stays allowed (security review M1)
     *
     * @throws TurnRefused
     */
    public static function resolve(CapabilityClaims $claims, ?Permission $permission, bool $refuseWhilePaused = false): self
    {
        if (! $claims->isDirectorTurn() || $claims->userId === null || $claims->turnId === null) {
            throw new TurnRefused('forbidden', 403, 'This tool is available to Director turn tokens only.');
        }
        $user = User::query()->find($claims->userId);
        if (! $user instanceof User) {
            throw new TurnRefused('invalid_token', 401, 'Capability token rejected.');
        }
        $turnId = $claims->turnId;
        $turn = app(DatabaseScope::class)->runAsUser($user->id, fn (): ?DirectorTurn => DirectorTurn::query()->find($turnId));
        if (! $turn instanceof DirectorTurn || $turn->turnStatus() !== TurnStatus::Running) {
            throw new TurnRefused('turn_not_running', 409, 'This Director turn is no longer running.');
        }
        if ($permission !== null && ! Gate::forUser($user)->allows($permission->value)) {
            throw new TurnRefused('forbidden', 403, 'The user this Director turn acts for may not do this.');
        }
        if ($refuseWhilePaused && GetDashboardCounters::aiPaused()) {
            throw new TurnRefused('paused', 409, 'All AI work is paused.');
        }

        return new self($user, $turn);
    }

    /** The context when the token is a Director turn token, else null (step tokens get no cards). */
    public static function optional(CapabilityClaims $claims): ?self
    {
        return $claims->isDirectorTurn() ? self::resolve($claims, null) : null;
    }
}
