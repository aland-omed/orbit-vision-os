<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure\Embeddings;

use App\Modules\Knowledge\Domain\EmbeddingProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** OpenAI embeddings adapter. Built only when a key is configured; the key is never logged or returned. */
final readonly class OpenAiEmbeddingProvider implements EmbeddingProvider
{
    /** USD per one million input tokens (text-embedding-3-small list price; an estimate). */
    private const USD_PER_MILLION = '0.02';

    public function __construct(private string $apiKey, private string $model = 'text-embedding-3-small') {}

    public function status(): array
    {
        return ['state' => 'ready', 'reason' => null];
    }

    public function model(): string
    {
        return $this->model;
    }

    public function embed(array $texts): array
    {
        if ($texts === []) {
            return ['vectors' => [], 'input_tokens' => 0];
        }
        $response = Http::withToken($this->apiKey)->timeout(30)->acceptJson()
            ->post('https://api.openai.com/v1/embeddings', ['model' => $this->model, 'input' => $texts]);
        if (! $response->successful()) {
            throw new RuntimeException('Embedding request failed with HTTP '.$response->status().'.');
        }
        $data = $response->json('data');
        if (! is_array($data) || count($data) !== count($texts)) {
            throw new RuntimeException('Embedding response did not match the request.');
        }
        $vectors = [];
        foreach ($data as $row) {
            $v = is_array($row) ? ($row['embedding'] ?? null) : null;
            if (! is_array($v) || count($v) !== self::DIMENSIONS) {
                throw new RuntimeException('Embedding dimension mismatch.');
            }
            $vectors[(int) ($row['index'] ?? count($vectors))] = array_map(floatval(...), array_values($v));
        }
        ksort($vectors);

        return ['vectors' => array_values($vectors), 'input_tokens' => (int) $response->json('usage.total_tokens', 0)];
    }

    public function estimateUsd(int $inputTokens): string
    {
        return bcdiv(bcmul((string) $inputTokens, self::USD_PER_MILLION, 12), '1000000', 12);
    }
}
