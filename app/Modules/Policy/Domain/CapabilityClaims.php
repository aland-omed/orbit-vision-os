<?php

declare(strict_types=1);

namespace App\Modules\Policy\Domain;

use App\Modules\Shared\Domain\ClientId;

/**
 * Validated claims of a capability token. A null client means `*`: the Director's
 * all-clients access. `userId` and `turnId` are set only on a per-turn Director token (ADR 0013).
 */
final readonly class CapabilityClaims
{
    /** @param list<CapabilityScope> $scopes */
    public function __construct(
        public string $jti,
        public ?ClientId $clientId,
        public string $roleKey,
        public array $scopes,
        public ?string $runId,
        public ?string $stepId,
        public string $imageBudgetUsd,
        public int $expiresAt,
        public ?string $userId = null,
        public ?string $turnId = null,
    ) {}

    /** A per-turn Director token bound to a user and a turn (ADR 0013). */
    public function isDirectorTurn(): bool
    {
        return $this->roleKey === 'director' && $this->clientId === null && $this->userId !== null && $this->turnId !== null;
    }

    public function allows(CapabilityScope $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function isAllClients(): bool
    {
        return $this->clientId === null;
    }
}
