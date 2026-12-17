<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Domain;

/** Swappable embedding adapter. Callers must check status() first; embed() on a provider that is not ready throws. */
interface EmbeddingProvider
{
    public const DIMENSIONS = 1536;

    /** @return array{state: 'ready'|'not_configured', reason: string|null} */
    public function status(): array;

    public function model(): string;

    /**
     * @param  list<string>  $texts
     * @return array{vectors: list<list<float>>, input_tokens: int}
     */
    public function embed(array $texts): array;

    /** Estimated USD for this many input tokens, as a plain decimal string. */
    public function estimateUsd(int $inputTokens): string;
}
