<?php

declare(strict_types=1);

namespace App\Modules\Policy\Domain;

/**
 * The web domain policy (docs/TOOL-PERMISSIONS.md): the allowlist in
 * config/orbit/research_sources.php, the same list `GET /internal/v1/policy/state` serves to the
 * agent's gate. A host passes when it equals an allowed domain or is a subdomain of one at a dot
 * boundary (`www.rudaw.net` for `rudaw.net`; never `notrudaw.net` or `rudaw.net.evil.example`).
 * Laravel re-checks here what the gate checked (rule 3: the prompt is never the enforcement point).
 */
final class WebDomainPolicy
{
    public const TIERS = ['official', 'press', 'other'];

    /** @return list<string> lowercase host names */
    public static function domains(): array
    {
        $domains = [];
        foreach ((array) config('orbit.research_sources.domains', []) as $domain) {
            if (is_string($domain) && $domain !== '') {
                $domains[] = strtolower($domain);
            }
        }

        return array_values(array_unique($domains));
    }

    /**
     * The allowed domain the host belongs to, or null. `$extra` are run-specific hosts the owner named
     * (OwnerUrls); they allow that host and its subdomains for the one run only.
     *
     * @param  list<string>  $extra
     */
    public static function matchedDomain(string $host, array $extra = []): ?string
    {
        $host = strtolower($host);
        if ($host === '' || str_ends_with($host, '.') || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return null;
        }
        $best = null;
        foreach ([...self::domains(), ...$extra] as $domain) {
            if ($host === $domain || str_ends_with($host, ".{$domain}")) {
                $best = $best === null || strlen($domain) > strlen($best) ? $domain : $best;
            }
        }

        return $best;
    }

    /**
     * The host of an absolute http(s) URL that passes the URL rules (port 80 or 443, no user info,
     * no whitespace or backslash, at most 2,048 characters), or null.
     */
    public static function hostOf(string $url): ?string
    {
        if (strlen($url) > 2048 || preg_match('/[\s\\\\\x00-\x1f\x7f]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || ! isset($parts['host'])) {
            return null;
        }
        if (isset($parts['port']) && ! in_array($parts['port'], [80, 443], true)) {
            return null;
        }

        return strtolower($parts['host']);
    }

    /**
     * Whether the URL passes the URL rules and its host is on the allowlist (or in `$extra`).
     *
     * @param  list<string>  $extra
     */
    public static function allows(string $url, array $extra = []): bool
    {
        $host = self::hostOf($url);

        return $host !== null && self::matchedDomain($host, $extra) !== null;
    }

    /** `official`, `press` or `other`, from config('orbit.research_sources.trust_tiers'). */
    public static function trustTier(string $domain): string
    {
        // Read the whole map: a domain contains dots, which config() would treat as a key path.
        $tiers = config('orbit.research_sources.trust_tiers', []);
        $tier = is_array($tiers) ? ($tiers[$domain] ?? null) : null;

        return is_string($tier) && in_array($tier, self::TIERS, true) ? $tier : 'other';
    }
}
