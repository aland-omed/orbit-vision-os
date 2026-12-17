<?php

declare(strict_types=1);

namespace App\Modules\Policy\Http;

use App\Modules\Director\Application\DirectorToolContext;
use App\Modules\Director\Domain\TurnRefused;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Policy\Application\ValidateCapabilityToken;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\InvalidCapabilityToken;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/internal/v1` gate: `capability:<scope>`. Validates the bearer capability token, checks the
 * endpoint's scope, then runs the request inside the token's database scope so RLS enforces
 * client isolation on every query the controller makes.
 */
final readonly class AuthenticateCapabilityToken
{
    public const ATTRIBUTE = 'orbit.capability';

    public function __construct(private ValidateCapabilityToken $validate, private DatabaseScope $scope) {}

    public function handle(Request $request, Closure $next, string $requiredScope): Response
    {
        $jwt = $request->bearerToken();
        if ($jwt === null || $jwt === '') {
            return ApiResponse::error('unauthenticated', 'Capability token required.', 401);
        }

        try {
            $claims = $this->validate->handle($jwt);
        } catch (InvalidCapabilityToken $e) {
            // The reason is logged, not returned: callers learn only that the token was rejected.
            Log::warning('capability token rejected', ['reason' => $e->getMessage(), 'path' => $request->path()]);

            return ApiResponse::error('invalid_token', 'Capability token rejected.', 401);
        }

        $scope = CapabilityScope::from($requiredScope);
        if (! $claims->allows($scope)) {
            return ApiResponse::error('scope', "Token lacks scope {$scope->value}.", 403);
        }

        // A Director turn token works only while its turn runs and its user may still use the
        // Director, for reads too (security review L6, ADR 0013).
        if ($claims->isDirectorTurn()) {
            try {
                DirectorToolContext::resolve($claims, Permission::ViewOffice);
            } catch (TurnRefused $e) {
                return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
            }
        }

        $request->attributes->set(self::ATTRIBUTE, $claims);

        /** @var Closure(): Response $run */
        $run = fn (): Response => $next($request);

        return $claims->clientId === null
            ? $this->scope->runAsAllClientsRead($run)
            : $this->scope->runAsClient($claims->clientId, $run);
    }

    public static function claims(Request $request): CapabilityClaims
    {
        $claims = $request->attributes->get(self::ATTRIBUTE);
        assert($claims instanceof CapabilityClaims);

        return $claims;
    }
}
