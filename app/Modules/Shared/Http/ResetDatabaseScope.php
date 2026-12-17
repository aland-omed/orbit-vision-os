<?php

declare(strict_types=1);

namespace App\Modules\Shared\Http;

use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global middleware: every request starts with no database scope, whatever a reused
 * connection carried before.
 */
final readonly class ResetDatabaseScope
{
    public function __construct(private DatabaseScope $scope) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->scope->reset();

        /** @var Response */
        return $next($request);
    }
}
