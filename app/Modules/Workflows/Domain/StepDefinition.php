<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use App\Modules\Costs\Domain\Usd;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\RoleScopes;

/** One step of a workflow definition (docs/WORKFLOWS.md, definition file format). */
final readonly class StepDefinition
{
    /** Rounds of model work for a gated output: the original and one revision (rule 9). */
    public const DEFAULT_REVISION_ROUNDS = 2;

    public const MAX_REVISION_ROUNDS = 5;

    /**
     * @param  list<string>  $inputFrom
     * @param  array<string, mixed>  $outputSchema  JSON Schema of the envelope's `output` only
     * @param  list<CapabilityScope>|null  $scopes  the step's declared scopes (a subset of the role's
     *                                              row, checked at load), or null for the full row
     */
    public function __construct(
        public string $key,
        public string $role,
        public string $model,
        public string $effort,
        public array $inputFrom,
        public string $brief,
        public array $outputSchema,
        public int $maxTurns,
        public Usd $maxBudgetUsd,
        public Usd $imageBudgetUsd,
        public int $deadlineSeconds,
        public string $gate,
        public ?string $parallelGroup,
        public int $maxAttempts,
        public ?array $scopes = null,
        public int $revisionRounds = self::DEFAULT_REVISION_ROUNDS,
    ) {}

    /**
     * The scopes a capability token for this step carries: the role's row of the matrix, narrowed
     * to the step's declared scopes when it has any. Always the intersection, so a definition
     * loaded before the matrix shrank can never widen a token.
     *
     * @return list<CapabilityScope>
     */
    public function tokenScopes(): array
    {
        $role = RoleScopes::forRole($this->role);
        if ($this->scopes === null) {
            return $role;
        }

        return array_values(array_filter($role, fn (CapabilityScope $s): bool => in_array($s, $this->scopes, true)));
    }

    /** Revisions a person may ask for before the next attempt is blocked for a human. */
    public function maxRevisions(): int
    {
        return $this->revisionRounds - 1;
    }

    public function ceiling(): Usd
    {
        return $this->maxBudgetUsd->plus($this->imageBudgetUsd);
    }

    /** The approval kind when the gate is `approval:<kind>`, else null. */
    public function approvalKind(): ?string
    {
        return str_starts_with($this->gate, 'approval:') ? substr($this->gate, 9) : null;
    }

    /**
     * The full envelope schema the agent and Laravel both use (docs/PROTOCOLS.md section 4).
     *
     * @return array<string, mixed>
     */
    public function envelopeSchema(): array
    {
        return StructuredOutputSchema::envelope($this->outputSchema);
    }
}
