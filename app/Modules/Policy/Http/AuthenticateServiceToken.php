<?php

declare(strict_types=1);

namespace App\Modules\Policy\Http;

use App\Modules\Shared\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service-to-service calls without client data (health, lifecycle bootstrap). Constant-time compare.
 */
final class AuthenticateServiceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('orbit.service_token');
        $given = $request->bearerToken();
        if (! is_string($expected) || $expected === '' || $given === null || ! hash_equals($expected, $given)) {
            return ApiResponse::error('unauthenticated', 'Service token required.', 401);
        }

        /** @var Response */
        return $next($request);
    }
}
