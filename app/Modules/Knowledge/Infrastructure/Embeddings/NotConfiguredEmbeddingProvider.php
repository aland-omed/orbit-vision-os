<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure\Embeddings;

use App\Modules\Knowledge\Domain\EmbeddingProvider;
use RuntimeException;

/** Used when no key is configured. Reports not_configured, calls nothing, returns no vectors. */
final readonly class NotConfiguredEmbeddingProvider implements EmbeddingProvider
{
    public function __construct(private string $reason, private string $model = 'text-embedding-3-small') {}

    public function status(): array
    {
        return ['state' => 'not_configured', 'reason' => $this->reason];
    }

    public function model(): string
    {
        return $this->model;
    }

    public function embed(array $texts): array
    {
        throw new RuntimeException('Embedding provider is not configured: '.$this->reason);
    }

    public function estimateUsd(int $inputTokens): string
    {
        return '0';
    }
}
