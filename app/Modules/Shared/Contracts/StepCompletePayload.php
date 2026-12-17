<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Costs\Domain\Usd;

/**
 * Body of `POST /internal/v1/steps/{id}/complete` (docs/API-CONTRACTS.md section C), shared with
 * `services/agent/src/contracts/stepComplete.ts` through `contracts/fixtures/step_complete.json`.
 */
final readonly class StepCompletePayload
{
    private const NAME = 'step_complete';

    /**
     * @param  array<string, mixed>  $structuredOutput
     * @param  list<ModelUsage>  $modelUsage
     */
    public function __construct(
        public array $structuredOutput,
        public array $modelUsage,
        public Usd $totalCostUsdEstimate,
        public int $numTurns,
        public string $sessionId,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $output = $data['structured_output'] ?? null;
        if (! is_array($output) || array_is_list($output)) {
            throw ContractViolation::field(self::NAME, 'structured_output', 'an object');
        }
        $models = $data['model_usage'] ?? null;
        if (! is_array($models) || ($models !== [] && array_is_list($models))) {
            throw ContractViolation::field(self::NAME, 'model_usage', 'an object keyed by model id');
        }
        $usage = [];
        foreach ($models as $model => $u) {
            if (! is_string($model) || $model === '' || ! is_array($u)) {
                throw ContractViolation::field(self::NAME, 'model_usage', 'an object of usage objects');
            }
            $usage[] = new ModelUsage(
                model: $model,
                inputTokens: self::count($u, 'inputTokens'),
                outputTokens: self::count($u, 'outputTokens'),
                cacheReadTokens: self::count($u, 'cacheReadInputTokens'),
                cacheWriteTokens: self::count($u, 'cacheCreationInputTokens'),
                costUsd: self::usd($u['costUSD'] ?? null, "model_usage.{$model}.costUSD"),
            );
        }
        $tokens = $data['usage'] ?? [];
        if (! is_array($tokens) || ($tokens !== [] && array_is_list($tokens))) {
            throw ContractViolation::field(self::NAME, 'usage', 'an object');
        }
        foreach ($tokens as $key => $value) {
            if (! is_int($value) || $value < 0) {
                throw ContractViolation::field(self::NAME, "usage.{$key}", 'a non-negative integer');
            }
        }
        $turns = $data['num_turns'] ?? null;
        if (! is_int($turns) || $turns < 0) {
            throw ContractViolation::field(self::NAME, 'num_turns', 'a non-negative integer');
        }
        $session = $data['session_id'] ?? null;
        if (! is_string($session) || preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $session) !== 1) {
            throw ContractViolation::field(self::NAME, 'session_id', 'up to 128 characters of [A-Za-z0-9._:-]');
        }

        return new self($output, $usage, self::usd($data['total_cost_usd_estimate'] ?? null, 'total_cost_usd_estimate'), $turns, $session);
    }

    /** @param array<mixed> $u */
    private static function count(array $u, string $key): int
    {
        $v = $u[$key] ?? 0;
        if (! is_int($v) || $v < 0) {
            throw ContractViolation::field(self::NAME, $key, 'a non-negative integer');
        }

        return $v;
    }

    private static function usd(mixed $value, string $field): Usd
    {
        // JSON numbers only, like the Zod schema.
        if (! is_int($value) && ! is_float($value)) {
            throw ContractViolation::field(self::NAME, $field, 'a non-negative number');
        }
        try {
            return Usd::of($value);
        } catch (\InvalidArgumentException) {
            throw ContractViolation::field(self::NAME, $field, 'a non-negative number');
        }
    }
}
