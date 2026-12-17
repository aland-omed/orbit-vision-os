<?php

declare(strict_types=1);

namespace App\Modules\Policy\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /internal/v1/policy/state` accepts a step's capability token or, for the agent service's
 * readiness probe, the service token alone (docs/API-CONTRACTS.md section C.1). With the service
 * token no claims are set and the request runs with no database scope, so it can read only
 * agency-level state (system flags, configuration); client rows stay invisible.
 */
final readonly class AuthenticateCapabilityOrServiceToken
{
    public const SERVICE_ATTRIBUTE = 'orbit.service_token';

    public function __construct(private AuthenticateCapabilityToken $capability) {}

    public function handle(Request $request, Closure $next, string $requiredScope): Response
    {
        $expected = config('orbit.service_token');
        $given = $request->bearerToken();
        if (is_string($expected) && $expected !== '' && is_string($given) && hash_equals($expected, $given)) {
            $request->attributes->set(self::SERVICE_ATTRIBUTE, true);

            /** @var Response */
            return $next($request);
        }

        return $this->capability->handle($request, $next, $requiredScope);
    }
}
