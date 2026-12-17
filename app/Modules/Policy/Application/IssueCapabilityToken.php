<?php

declare(strict_types=1);

namespace App\Modules\Policy\Application;

use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\RoleScopes;
use App\Modules\Policy\Infrastructure\CapabilityToken;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Firebase\JWT\JWT;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Issues an HS256 capability token for one step (or the Director, with a null client meaning `*`)
 * and records it so it can be revoked. Scopes are limited to the role's row in the matrix; a `*`
 * token is read-only unless it is the per-turn Director token (forDirectorTurn, ADR 0013).
 */
final readonly class IssueCapabilityToken
{
    public function __construct(private DatabaseScope $scope) {}

    /** @param list<CapabilityScope> $scopes */
    public function handle(
        ?ClientId $clientId,
        string $roleKey,
        array $scopes,
        ?string $runId = null,
        ?string $stepId = null,
        string $imageBudgetUsd = '0',
        ?int $ttlSeconds = null,
    ): string {
        $secret = config('orbit.capability_jwt_secret');
        if (! is_string($secret) || strlen($secret) < 32) {
            throw new RuntimeException('ORBIT_CAPABILITY_JWT_SECRET is missing or shorter than 32 characters.');
        }

        RoleScopes::assertGrantable($roleKey, $scopes, allClients: $clientId === null);

        return $this->issue($clientId, $roleKey, $scopes, $runId, $stepId, $imageBudgetUsd, $ttlSeconds, null, null);
    }

    /**
     * The per-turn Director token (ADR 0013): client `*`, the read scopes plus `run:create`,
     * `run:stop`, `approval:request` and `ops:control`, bound to the user it acts for and to the
     * turn. Write tools re-check that user's own RBAC and act as the user; the token itself only
     * ever reads under `app.scope = all`.
     */
    public function forDirectorTurn(string $userId, string $turnId, int $ttlSeconds): string
    {
        if (! Str::isUuid($userId) || ! Str::isUuid($turnId)) {
            throw new InvalidArgumentException('A Director turn token needs a user id and a turn id.');
        }

        return $this->issue(null, 'director', RoleScopes::directorTurnScopes(), null, null, '0', $ttlSeconds, strtolower($userId), strtolower($turnId));
    }

    /** @param list<CapabilityScope> $scopes */
    private function issue(?ClientId $clientId, string $roleKey, array $scopes, ?string $runId, ?string $stepId, string $imageBudgetUsd, ?int $ttlSeconds, ?string $userId, ?string $turnId): string
    {
        $secret = config('orbit.capability_jwt_secret');
        if (! is_string($secret) || strlen($secret) < 32) {
            throw new RuntimeException('ORBIT_CAPABILITY_JWT_SECRET is missing or shorter than 32 characters.');
        }
        if (preg_match('/^\d{1,6}(\.\d{1,4})?$/', $imageBudgetUsd) !== 1) {
            throw new InvalidArgumentException('image_budget_usd must be a non-negative decimal with up to 4 places.');
        }
        $ttl = $ttlSeconds ?? (int) config('orbit.capability_ttl_seconds');
        if ($ttl <= 0) {
            throw new InvalidArgumentException('Capability token TTL must be positive.');
        }

        // Postgres returns UUIDs lowercase; store and sign them the same way so validation matches.
        $runId = $runId === null ? null : strtolower($runId);
        $stepId = $stepId === null ? null : strtolower($stepId);

        $jti = (string) Str::uuid7();
        $now = time();
        $exp = $now + $ttl;
        $scopeValues = array_map(fn (CapabilityScope $s): string => $s->value, $scopes);

        $this->scope->runAsOwner(fn () => CapabilityToken::query()->create([
            'jti' => $jti,
            'client_id' => $clientId?->value,
            'role_key' => $roleKey,
            'scopes' => $scopeValues,
            'run_id' => $runId,
            'step_id' => $stepId,
            'image_budget_usd' => $imageBudgetUsd,
            'expires_at' => date(DATE_ATOM, $exp),
            'user_id' => $userId,
            'director_turn_id' => $turnId,
        ]));

        return JWT::encode([
            'iss' => 'orbit',
            'aud' => ValidateCapabilityToken::AUDIENCE,
            'jti' => $jti,
            'iat' => $now,
            'exp' => $exp,
            'client_id' => $clientId->value ?? '*',
            'role_key' => $roleKey,
            'scopes' => $scopeValues,
            'run_id' => $runId,
            'step_id' => $stepId,
            'image_budget_usd' => $imageBudgetUsd,
            'user_id' => $userId,
            'turn_id' => $turnId,
        ], $secret, 'HS256');
    }
}
