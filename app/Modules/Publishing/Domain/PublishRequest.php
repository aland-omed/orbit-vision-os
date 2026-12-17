<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Domain;

use Carbon\CarbonImmutable;

/** What one platform call sequence needs. Never holds a token. */
final readonly class PublishRequest
{
    /**
     * @param  list<array{url: string, kind: string}>  $media
     * @param  'SELF_ONLY'|'PUBLIC_TO_EVERYONE'  $tiktokPrivacy
     */
    public function __construct(
        public string $accountExternalId,
        public string $format,
        public string $caption,
        public array $media,
        public CarbonImmutable $scheduledFor,
        public string $tiktokPrivacy = 'SELF_ONLY',
    ) {}
}
