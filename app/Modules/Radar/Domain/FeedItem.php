<?php

declare(strict_types=1);

namespace App\Modules\Radar\Domain;

/** One item of a news feed: a lead for the Researcher, never evidence by itself. */
final readonly class FeedItem
{
    public function __construct(public string $title, public string $link, public ?string $publishedAt) {}

    /** @return array{title: string, link: string, published_at: string|null} */
    public function toArray(): array
    {
        return ['title' => $this->title, 'link' => $this->link, 'published_at' => $this->publishedAt];
    }
}
