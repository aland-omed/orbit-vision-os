<?php

declare(strict_types=1);

namespace App\Modules\Research\Domain;

use Carbon\CarbonImmutable;

/** The body of `POST /internal/v1/research/fetch`, validated (docs/API-CONTRACTS.md section B). */
final readonly class FetchRecord
{
    public function __construct(
        public string $url,
        public string $finalUrl,
        public CarbonImmutable $fetchedAt,
        public int $httpStatus,
        public ?string $contentType,
        public string $contentSha256,
        public int $byteLength,
        public bool $truncated,
    ) {}

    /** sha256 of the canonical body: the same key must carry the same body. */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([
            $this->url, $this->finalUrl, $this->fetchedAt->utc()->format('Y-m-d\TH:i:s.u\Z'), $this->httpStatus,
            $this->contentType, $this->contentSha256, $this->byteLength, $this->truncated,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
