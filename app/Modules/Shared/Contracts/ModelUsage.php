<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Costs\Domain\Usd;

/** One entry of the Agent SDK `modelUsage` map. `costUsd` is the SDK's estimate. */
final readonly class ModelUsage
{
    public function __construct(
        public string $model,
        public int $inputTokens,
        public int $outputTokens,
        public int $cacheReadTokens,
        public int $cacheWriteTokens,
        public Usd $costUsd,
    ) {}
}
