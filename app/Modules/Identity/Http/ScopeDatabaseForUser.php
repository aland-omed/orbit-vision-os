<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http;

use App\Modules\Identity\Application\UserDatabaseScope;
use App\Modules\Identity\Infrastructure\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs a signed-in user's request inside the database scope their role allows (UserDatabaseScope),
 * with `app.user_id` set to the user for the per-user tables.
 */
final readonly class ScopeDatabaseForUser
{
    public function __construct(private UserDatabaseScope $scope) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        /** @var Closure(): Response $run */
        $run = fn (): Response => $next($request);

        if (! $user instanceof User) {
            return $run();
        }

        return $this->scope->run($user, $run);
    }
}
