<?php

declare(strict_types=1);

namespace App\Modules\Policy\Domain;

use InvalidArgumentException;

/**
 * The "Scopes by role" matrix from docs/TOOL-PERMISSIONS.md. Token issuance refuses any scope
 * outside a role's row, and only the Director may hold an all-clients (`*`) token, read scopes only.
 */
final class RoleScopes
{
    /** Scopes every runtime role holds. */
    private const COMMON = ['context:read', 'graph:read', 'knowledge:read', 'artifact:read'];

    /** @var array<string, list<string>> */
    private const EXTRA = [
        'director' => ['run:create', 'run:stop', 'approval:request', 'approval:record', 'ops:read', 'ops:control'],
        'account_lead' => ['knowledge:propose', 'web:read'],
        'researcher' => ['knowledge:propose', 'artifact:write', 'web:read'],
        'strategist' => ['artifact:write', 'approval:request', 'consult:ask'],
        'creative_director' => ['artifact:write', 'approval:request', 'consult:ask'],
        'writer' => ['artifact:write', 'consult:ask'],
        'localizer' => ['artifact:write', 'approval:request', 'consult:ask'],
        'designer' => ['artifact:write', 'approval:request', 'consult:ask', 'image:generate', 'render:use', 'qa:run', 'template:request'],
        'reviewer' => ['artifact:write', 'render:use', 'qa:run', 'template:request'],
        'producer' => ['artifact:write', 'approval:request', 'consult:ask', 'production:write', 'publish:schedule'],
        'ads_analyst' => ['knowledge:propose', 'artifact:write', 'approval:request', 'ads:read', 'ads:propose'],
    ];

    /** @return list<CapabilityScope> */
    public static function forRole(string $roleKey): array
    {
        if (! array_key_exists($roleKey, self::EXTRA)) {
            throw new InvalidArgumentException("Unknown role {$roleKey}.");
        }

        return array_map(
            fn (string $s): CapabilityScope => CapabilityScope::from($s),
            [...self::COMMON, ...self::EXTRA[$roleKey]],
        );
    }

    /** @return list<CapabilityScope> */
    public static function allClientsReadScopes(): array
    {
        return array_map(fn (string $s): CapabilityScope => CapabilityScope::from($s), self::COMMON);
    }

    /**
     * Scopes of the per-turn Director token (ADR 0013): the read set plus the Director's write tools
     * and `ops:read` for alerts, never `approval:record` or `ops:control`. Granted only bound to a
     * user and a turn.
     *
     * @return list<CapabilityScope>
     */
    public static function directorTurnScopes(): array
    {
        return [
            ...self::allClientsReadScopes(),
            CapabilityScope::RunCreate,
            CapabilityScope::RunStop,
            CapabilityScope::ApprovalRequest,
            CapabilityScope::OpsRead,
        ];
    }

    /**
     * Whether an all-clients token's scopes are valid for its binding: read scopes only, unless it
     * is a per-turn Director token, which may hold exactly the Director turn scopes.
     *
     * @param  list<CapabilityScope>  $scopes
     */
    public static function allClientsScopesValid(string $roleKey, array $scopes, bool $turnBound): bool
    {
        if ($roleKey !== 'director') {
            return false;
        }
        $allowed = $turnBound ? self::directorTurnScopes() : self::allClientsReadScopes();
        foreach ($scopes as $scope) {
            if (! in_array($scope, $allowed, true)) {
                return false;
            }
        }

        return $scopes !== [];
    }

    /**
     * @param  list<CapabilityScope>  $scopes
     *
     * @throws InvalidArgumentException when the request exceeds the matrix
     */
    public static function assertGrantable(string $roleKey, array $scopes, bool $allClients): void
    {
        if ($scopes === []) {
            throw new InvalidArgumentException('A capability token needs at least one scope.');
        }
        $allowed = $allClients
            ? ($roleKey === 'director' ? self::allClientsReadScopes() : [])
            : self::forRole($roleKey);
        if ($allClients && $allowed === []) {
            throw new InvalidArgumentException("Only the director may hold an all-clients token, not {$roleKey}.");
        }
        foreach ($scopes as $scope) {
            if (! in_array($scope, $allowed, true)) {
                throw new InvalidArgumentException("Role {$roleKey} may not hold scope {$scope->value}".($allClients ? ' on an all-clients token.' : '.'));
            }
        }
    }
}
