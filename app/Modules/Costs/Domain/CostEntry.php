<?php

declare(strict_types=1);

namespace App\Modules\Costs\Domain;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** One cost to record. The idempotency key makes recording the same operation twice a no-op. */
final readonly class CostEntry
{
    public function __construct(
        public string $provider,
        public ?string $model,
        public string $operation,
        public Usd $usdEstimate,
        public string $idempotencyKey,
        public ?string $stepId = null,
        public ?string $runId = null,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
        public int $images = 0,
        public ?CarbonImmutable $occurredAt = null,
        /** Client of agency-level work outside any run (a Codex template task); a run's own client wins. */
        public ?string $clientId = null,
    ) {
        if (! in_array($provider, ['anthropic', 'openai'], true)) {
            throw new InvalidArgumentException("Unknown provider {$provider}.");
        }
        if (min($inputTokens, $outputTokens, $cacheReadTokens, $cacheWriteTokens, $images) < 0) {
            throw new InvalidArgumentException('Counts must be non-negative.');
        }
        if (preg_match('/^[A-Za-z0-9:._-]{8,255}$/', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Invalid idempotency key.');
        }
    }
}
