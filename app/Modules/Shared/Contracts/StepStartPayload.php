<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use Illuminate\Support\Str;
use stdClass;

/**
 * Body of the agent service's `POST /steps/start` (docs/API-CONTRACTS.md section C), checked
 * against `contracts/fixtures/step_start.json`. Laravel builds it; `fromArray` exists so the
 * shared fixture can prove both sides read the same shape.
 */
final readonly class StepStartPayload
{
    private const NAME = 'step_start';

    /**
     * @param  array<string, mixed>  $outputSchema
     * @param  array<string, mixed>  $agents
     */
    public function __construct(
        public string $runId,
        public string $stepId,
        public string $roleKey,
        public string $model,
        public string $effort,
        public ?string $promptVersion,
        public string $capabilityToken,
        public string $contextPackId,
        public string $brief,
        public array $outputSchema,
        public int $maxTurns,
        public float $maxBudgetUsd,
        public float $imageBudgetUsd,
        public int $deadlineSeconds,
        public array $agents = [],
        public ?string $systemPrompt = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'run_id' => $this->runId,
            'step_id' => $this->stepId,
            'role_key' => $this->roleKey,
            'model' => $this->model,
            'effort' => $this->effort,
            'prompt_version' => $this->promptVersion,
            // The prompt version's text, null exactly when prompt_version is (p1.roles_v0).
            'system_prompt' => $this->systemPrompt,
            'capability_token' => $this->capabilityToken,
            'context_pack_id' => $this->contextPackId,
            'brief' => $this->brief,
            'output_schema' => $this->outputSchema,
            'limits' => [
                'max_turns' => $this->maxTurns,
                'max_budget_usd' => $this->maxBudgetUsd,
                'image_budget_usd' => $this->imageBudgetUsd,
                'deadline_s' => $this->deadlineSeconds,
            ],
            // An empty map must stay a JSON object.
            'agents' => $this->agents === [] ? new stdClass : $this->agents,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        foreach (['run_id', 'step_id', 'context_pack_id'] as $field) {
            if (! is_string($data[$field] ?? null) || ! Str::isUuid($data[$field])) {
                throw ContractViolation::field(self::NAME, $field, 'a UUID');
            }
        }
        foreach (['role_key', 'model', 'effort', 'capability_token', 'brief'] as $field) {
            if (! is_string($data[$field] ?? null) || $data[$field] === '') {
                throw ContractViolation::field(self::NAME, $field, 'a non-empty string');
            }
        }
        $prompt = $data['prompt_version'] ?? null;
        if ($prompt !== null && ! is_string($prompt)) {
            throw ContractViolation::field(self::NAME, 'prompt_version', 'a string or null');
        }
        // Read as null when absent: the shared fixture predates the key (docs/API-CONTRACTS.md C).
        $system = $data['system_prompt'] ?? null;
        if ($system !== null && (! is_string($system) || $system === '')) {
            throw ContractViolation::field(self::NAME, 'system_prompt', 'a non-empty string or null');
        }
        if (($system === null) !== ($prompt === null)) {
            throw ContractViolation::field(self::NAME, 'system_prompt', 'set exactly when prompt_version is set');
        }
        $schema = $data['output_schema'] ?? null;
        if (! is_array($schema) || $schema === [] || array_is_list($schema)) {
            throw ContractViolation::field(self::NAME, 'output_schema', 'a JSON Schema object');
        }
        $limits = $data['limits'] ?? null;
        if (! is_array($limits)) {
            throw ContractViolation::field(self::NAME, 'limits', 'an object');
        }
        foreach (['max_turns', 'deadline_s'] as $field) {
            if (! is_int($limits[$field] ?? null) || $limits[$field] < 1) {
                throw ContractViolation::field(self::NAME, "limits.{$field}", 'a positive integer');
            }
        }
        foreach (['max_budget_usd', 'image_budget_usd'] as $field) {
            $v = $limits[$field] ?? null;
            if ((! is_int($v) && ! is_float($v)) || $v < 0) {
                throw ContractViolation::field(self::NAME, "limits.{$field}", 'a non-negative number');
            }
        }
        $agents = $data['agents'] ?? null;
        if (! is_array($agents) || ($agents !== [] && array_is_list($agents))) {
            throw ContractViolation::field(self::NAME, 'agents', 'an object');
        }

        return new self(
            runId: $data['run_id'],
            stepId: $data['step_id'],
            roleKey: $data['role_key'],
            model: $data['model'],
            effort: $data['effort'],
            promptVersion: $prompt,
            capabilityToken: $data['capability_token'],
            contextPackId: $data['context_pack_id'],
            brief: $data['brief'],
            outputSchema: self::object($schema, 'output_schema'),
            maxTurns: $limits['max_turns'],
            maxBudgetUsd: (float) $limits['max_budget_usd'],
            imageBudgetUsd: (float) $limits['image_budget_usd'],
            deadlineSeconds: $limits['deadline_s'],
            agents: self::object($agents, 'agents'),
            systemPrompt: $system,
        );
    }

    /**
     * @param  array<mixed>  $value
     * @return array<string, mixed>
     */
    private static function object(array $value, string $field): array
    {
        $out = [];
        foreach ($value as $k => $v) {
            if (! is_string($k)) {
                throw ContractViolation::field(self::NAME, $field, 'an object');
            }
            $out[$k] = $v;
        }

        return $out;
    }
}
