<?php

declare(strict_types=1);

namespace App\Modules\Research\Application;

use App\Modules\Policy\Domain\WebDomainPolicy;
use App\Modules\Shared\Domain\RequestRefused;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Public page cache shared across clients (p7.cost_opt), keyed by URL and stored by content hash.
 *
 * It holds only what any client could fetch: https pages on the web domain policy, with no query
 * string, fragment or credentials (so no per-person content), never a page an owner named for one
 * run. Client facts never enter it. An entry keeps the time the page was actually fetched; a client
 * that reuses it records that time, not the time of reuse (rule 6). Entries expire after
 * `orbit.research_cache.ttl_hours`.
 */
final class SharedResearchCache
{
    public const MAX_BYTES = 1_000_000;

    /** @return array{final_url: string, fetched_at: string, content_hash: string, trust_tier: string, byte_length: int, content_text: string}|null */
    public function lookup(string $url, ?CarbonImmutable $now = null): ?array
    {
        if (! self::cacheable($url)) {
            return null;
        }
        $row = DB::table('research_cache')->where('url_hash', self::urlHash($url))->first();
        $now ??= CarbonImmutable::now();
        if ($row === null || CarbonImmutable::parse($row->expires_at)->lessThanOrEqualTo($now) || ! self::cacheable($row->final_url)) {
            return null;
        }
        $text = Storage::disk('local')->get((string) $row->content_ref);
        if (! is_string($text) || hash('sha256', $text) !== $row->content_hash) {
            return null;
        }

        return ['final_url' => $row->final_url, 'fetched_at' => CarbonImmutable::parse($row->fetched_at)->utc()->toIso8601ZuluString('microsecond'), 'content_hash' => $row->content_hash,
            'trust_tier' => $row->trust_tier, 'byte_length' => (int) $row->byte_length, 'content_text' => $text];
    }

    /** @return array{stored: bool, content_hash: string} */
    public function store(string $url, string $finalUrl, CarbonImmutable $fetchedAt, string $text, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        foreach ([$url, $finalUrl] as $u) {
            if (! self::cacheable($u)) {
                throw new RequestRefused('not_cacheable', 'Only public https pages on the web domain policy, without query or credentials, are cached.', 422);
            }
        }
        $bytes = strlen($text);
        if ($bytes === 0 || $bytes > self::MAX_BYTES) {
            throw new RequestRefused('not_cacheable', 'The page text must be between 1 byte and '.self::MAX_BYTES.' bytes.', 422);
        }
        if ($fetchedAt->lessThan($now->subMinutes(15)) || $fetchedAt->greaterThan($now->addMinutes(5))) {
            throw new RequestRefused('stale_fetch', 'fetched_at must be within the last 15 minutes: only a fresh fetch is stored.', 422);
        }
        $hash = hash('sha256', $text);
        $ref = "research_cache/{$hash}.txt";
        if (! Storage::disk('local')->exists($ref) && ! Storage::disk('local')->put($ref, $text)) {
            throw new RequestRefused('storage_unavailable', 'Cache storage is unavailable.', 503);
        }
        $host = (string) WebDomainPolicy::hostOf($finalUrl);
        $tier = WebDomainPolicy::trustTier((string) WebDomainPolicy::matchedDomain($host));
        $ttl = max(1, (int) config('orbit.research_cache.ttl_hours', 24));
        $values = ['url' => $url, 'final_url' => $finalUrl, 'host' => $host, 'fetched_at' => $fetchedAt->utc()->format('Y-m-d H:i:s.u\Z'), 'expires_at' => $fetchedAt->addHours($ttl)->utc()->format('Y-m-d H:i:s.u\Z'),
            'content_hash' => $hash, 'byte_length' => $bytes, 'trust_tier' => $tier, 'content_ref' => $ref];

        $existing = DB::table('research_cache')->where('url_hash', self::urlHash($url))->lockForUpdate()->first();
        if ($existing !== null && CarbonImmutable::parse($existing->expires_at)->greaterThan($now)) {
            // A fresh entry is kept with its original fetch time.
            return ['stored' => false, 'content_hash' => $existing->content_hash];
        }
        if ($existing !== null) {
            DB::table('research_cache')->where('id', $existing->id)->update($values);
        } else {
            DB::table('research_cache')->insertOrIgnore($values + ['id' => (string) Str::uuid7(), 'url_hash' => self::urlHash($url), 'created_at' => $now->utc()->format('Y-m-d H:i:s.u\Z')]);
        }

        return ['stored' => true, 'content_hash' => $hash];
    }

    public static function cacheable(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ! isset($parts['query']) && ! isset($parts['fragment'])
            && WebDomainPolicy::hostOf($url) !== null && WebDomainPolicy::allows($url);
    }

    private static function urlHash(string $url): string
    {
        return hash('sha256', $url);
    }
}
