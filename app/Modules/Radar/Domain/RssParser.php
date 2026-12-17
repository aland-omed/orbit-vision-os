<?php

declare(strict_types=1);

namespace App\Modules\Radar\Domain;

use App\Modules\Policy\Domain\WebDomainPolicy;
use Carbon\CarbonImmutable;
use Throwable;

/** Parses RSS 2.0 into feed items, keeping only https links on the web domain policy. */
final class RssParser
{
    /** @return list<FeedItem> */
    public static function parse(string $xml, int $limit): array
    {
        $previous = libxml_use_internal_errors(true);
        try {
            // No network or entity expansion: the feed is untrusted input.
            $doc = simplexml_load_string($xml, options: LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($doc === false || ! isset($doc->channel->item)) {
            return [];
        }
        $items = [];
        foreach ($doc->channel->item as $item) {
            $title = trim((string) $item->title);
            $link = trim((string) $item->link);
            if ($title === '' || ! str_starts_with($link, 'https://') || ! WebDomainPolicy::allows($link)) {
                continue;
            }
            $published = null;
            if (trim((string) $item->pubDate) !== '') {
                try {
                    $published = CarbonImmutable::parse((string) $item->pubDate)->utc()->toIso8601ZuluString();
                } catch (Throwable) {
                    $published = null;
                }
            }
            $items[] = new FeedItem(mb_substr($title, 0, 300), $link, $published);
            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }
}
