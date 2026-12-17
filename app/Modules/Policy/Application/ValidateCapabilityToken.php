<?php

declare(strict_types=1);

namespace App\Modules\Policy\Application;

use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\InvalidCapabilityToken;
use App\Modules\Policy\Domain\RoleScopes;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use stdClass;
use Throwable;

/**
 * Verifies signature, expiry, issuer and revocation, and that the stored row matches the claims.
 */
final readonly class ValidateCapabilityToken
{
    public const AUDIENCE = 'orbit-internal';

    public function __construct(private DatabaseScope $scope) {}

    public const COMPLETION_GRACE_SECONDS = 3600;

    public function handle(string $jwt): CapabilityClaims
    {
        return $this->verify($jwt, forCompletion: false)[0];
    }

    /**
     * The step-completion route only (docs/DECISIONS.md D1): signature, issuer, audience, the stored
     * row and its match with the claims are checked as usual, but a revoked or expired token is
     * accepted, so a cancelled, paused or recovered attempt can still report what it spent.
     *
     * @return array{0: CapabilityClaims, 1: CapabilityToken}
     */
    public function forCompletion(string $jwt): array
    {
        return $this->verify($jwt, forCompletion: true);
    }

    /** @return array{0: CapabilityClaims, 1: CapabilityToken} */
    private function verify(string $jwt, bool $forCompletion): array
    {
        $secret = config('orbit.capability_jwt_secret');
        if (! is_string($secret) || strlen($secret) < 32) {
            throw InvalidCapabilityToken::because('not_configured');
        }

        try {
            $payload = JWT::decode($jwt, new Key($secret, 'HS256'));
        } catch (ExpiredException $e) {
            // Thrown only after the signature was verified.
            if (! $forCompletion) {
                throw InvalidCapabilityToken::because('expired');
            }
            $payload = $e->getPayload();
            if (! $payload instanceof stdClass) {
                throw InvalidCapabilityToken::because('malformed');
            }
            // Review L6: the grace window for a completion report ends one hour after expiry.
            if (! is_int($payload->exp ?? null) || time() > $payload->exp + self::COMPLETION_GRACE_SECONDS) {
                throw InvalidCapabilityToken::because('expired');
            }
        } catch (Throwable) {
            throw InvalidCapabilityToken::because('invalid_signature');
        }

        $claims = $this->claims($payload);

        $row = $this->scope->runAsOwner(fn () => CapabilityToken::query()->find($claims->jti));
        if (! $row instanceof CapabilityToken) {
            throw InvalidCapabilityToken::because('unknown');
        }
        if ($row->revoked_at !== null && ! $forCompletion) {
            throw InvalidCapabilityToken::because('revoked');
        }
        $scopeValues = array_map(fn (CapabilityScope $s): string => $s->value, $claims->scopes);
        $matches = $row->client_id === $claims->clientId?->value
            && $row->role_key === $claims->roleKey
            && $row->scopes === $scopeValues
            && $row->run_id === $claims->runId
            && $row->step_id === $claims->stepId
            && $row->expires_at->getTimestamp() === $claims->expiresAt
            && $row->user_id === $claims->userId
            && $row->director_turn_id === $claims->turnId;
        if (! $matches) {
            throw InvalidCapabilityToken::because('mismatch');
        }

        return [$claims, $row];
    }

    private function claims(stdClass $p): CapabilityClaims
    {
        $ok = ($p->iss ?? null) === 'orbit'
            && ($p->aud ?? null) === self::AUDIENCE
            && is_string($p->jti ?? null)
            && is_string($p->client_id ?? null)
            && is_string($p->role_key ?? null)
            && is_array($p->scopes ?? null)
            && is_int($p->exp ?? null);
        if (! $ok) {
            throw InvalidCapabilityToken::because('malformed');
        }

        $clientId = null;
        if ($p->client_id !== '*') {
            if (! ClientId::isValid($p->client_id)) {
                throw InvalidCapabilityToken::because('malformed');
            }
            $clientId = ClientId::fromString($p->client_id);
        }
        $userId = is_string($p->user_id ?? null) ? $p->user_id : null;
        $turnId = is_string($p->turn_id ?? null) ? $p->turn_id : null;
        if (($userId === null) !== ($turnId === null)) {
            throw InvalidCapabilityToken::because('malformed');
        }

        $scopes = [];
        foreach ($p->scopes as $value) {
            $scope = is_string($value) ? CapabilityScope::tryFrom($value) : null;
            if ($scope === null) {
                throw InvalidCapabilityToken::because('malformed');
            }
            $scopes[] = $scope;
        }

        // Defence in depth (ADR 0013): a `*` token is read-only unless it is a per-turn Director
        // token bound to a user and a turn; a binding on any other token is refused too.
        if ($clientId === null && ! RoleScopes::allClientsScopesValid($p->role_key, $scopes, turnBound: $userId !== null)) {
            throw InvalidCapabilityToken::because('scope_binding');
        }
        if ($userId !== null && ($clientId !== null || $p->role_key !== 'director')) {
            throw InvalidCapabilityToken::because('scope_binding');
        }

        return new CapabilityClaims(
            jti: $p->jti,
            clientId: $clientId,
            roleKey: $p->role_key,
            scopes: $scopes,
            runId: is_string($p->run_id ?? null) ? $p->run_id : null,
            stepId: is_string($p->step_id ?? null) ? $p->step_id : null,
            imageBudgetUsd: is_string($p->image_budget_usd ?? null) ? $p->image_budget_usd : '0',
            expiresAt: $p->exp,
            userId: $userId,
            turnId: $turnId,
        );
    }
}
