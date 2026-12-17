<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * Body of `POST /internal/v1/steps/{id}/fail` (docs/API-CONTRACTS.md section C.1), shared with
 * `services/agent/src/contracts/stepFail.ts` through `contracts/fixtures/step_fail.json`. The cost
 * fields are parsed exactly as `step_complete`'s; `spend_known` false means they are zero because
 * the spend is unknown.
 */
final readonly class StepFailPayload
{
    private const NAME = 'step_fail';

    public const REASONS = ['max_turns', 'max_budget', 'structured_output_retries', 'no_structured_output', 'execution_error', 'tools_unavailable', 'deadline', 'interrupted', 'shutdown', 'agent_restart', 'heartbeat_stop'];

    /** @param list<string> $errors */
    public function __construct(
        public string $reason,
        public string $detail,
        public array $errors,
        public bool $spendKnown,
        public StepCompletePayload $costs,
    ) {}

    public function sessionId(): string
    {
        return $this->costs->sessionId;
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $allowed = ['reason', 'detail', 'errors', 'spend_known', 'usage', 'model_usage', 'total_cost_usd_estimate', 'num_turns', 'session_id'];
        foreach (array_keys($data) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw ContractViolation::field(self::NAME, (string) $key, 'absent');
            }
        }
        $reason = $data['reason'] ?? null;
        if (! is_string($reason) || ! in_array($reason, self::REASONS, true)) {
            throw ContractViolation::field(self::NAME, 'reason', 'one of '.implode(', ', self::REASONS));
        }
        $detail = $data['detail'] ?? null;
        if (! is_string($detail) || mb_strlen($detail) > 200) {
            throw ContractViolation::field(self::NAME, 'detail', 'a string of at most 200 characters');
        }
        $errors = $data['errors'] ?? null;
        if (! is_array($errors) || ! array_is_list($errors) || count($errors) > 10) {
            throw ContractViolation::field(self::NAME, 'errors', 'a list of at most 10 strings');
        }
        $list = [];
        foreach ($errors as $error) {
            if (! is_string($error) || mb_strlen($error) > 500) {
                throw ContractViolation::field(self::NAME, 'errors', 'strings of at most 500 characters');
            }
            $list[] = $error;
        }
        $spendKnown = $data['spend_known'] ?? null;
        if (! is_bool($spendKnown)) {
            throw ContractViolation::field(self::NAME, 'spend_known', 'a boolean');
        }
        // The cost fields share step_complete's parser; structured_output is not part of a failure.
        try {
            $costs = StepCompletePayload::fromArray(['structured_output' => ['failure' => true]] + array_intersect_key($data, array_flip(['usage', 'model_usage', 'total_cost_usd_estimate', 'num_turns', 'session_id'])));
        } catch (ContractViolation $e) {
            throw new ContractViolation(str_replace('step_complete', self::NAME, $e->getMessage()));
        }

        return new self($reason, $detail, $list, $spendKnown, $costs);
    }
}
