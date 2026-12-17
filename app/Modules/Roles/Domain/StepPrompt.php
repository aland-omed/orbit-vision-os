<?php

declare(strict_types=1);

namespace App\Modules\Roles\Domain;

/**
 * What a step start sends for its role (docs/API-CONTRACTS.md section C, `POST /steps/start`): the
 * prompt version label, its text, and the subagents the step's token can run.
 */
final readonly class StepPrompt
{
    /** @param array<string, array<string, mixed>> $agents */
    public function __construct(
        public ?string $label,
        public ?string $systemPrompt,
        public array $agents,
    ) {}

    /** A role with no stored prompt: the agent service builds `agent-base-v0`. */
    public static function none(): self
    {
        return new self(null, null, []);
    }
}
