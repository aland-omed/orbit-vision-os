<?php

declare(strict_types=1);

namespace App\Modules\Policy\Domain;

/**
 * URLs the owner names when starting a client onboarding run (p2.onboarding). Naming a URL is the
 * owner's explicit act of allowing that host for that one run: the run's steps that hold `web:read`
 * may fetch it, nothing else. The hosts are never added to the standing allowlist, never reach other
 * runs, and the private-address and redirect checks of the fetch tool still apply.
 */
final class OwnerUrls
{
    public const MAX = 5;

    /** The trigger kind that carries owner URLs. */
    public const TRIGGER_KIND = 'onboarding';

    /**
     * Cleaned URLs (trimmed, distinct) or null when one of them is unusable: it must pass the URL rules
     * of WebDomainPolicy, name a host with a dot that is not an IP literal, and be at most 5 in all.
     *
     * @param  list<string>  $urls
     * @return list<string>|null
     */
    public static function clean(array $urls): ?array
    {
        $clean = [];
        foreach ($urls as $url) {
            $url = trim($url);
            $host = WebDomainPolicy::hostOf($url);
            if ($host === null || ! str_contains($host, '.') || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
                || preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host) !== 1 || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
                return null;
            }
            $clean[$url] = true;
        }
        $clean = array_keys($clean);

        return count($clean) > self::MAX ? null : array_map('strval', $clean);
    }

    /**
     * The hosts a run's trigger allows in addition to the standing allowlist.
     *
     * @param  array<string, mixed>|null  $trigger
     * @return list<string>
     */
    public static function hosts(?array $trigger): array
    {
        if ($trigger === null || ($trigger['kind'] ?? null) !== self::TRIGGER_KIND || ! is_array($trigger['urls'] ?? null)) {
            return [];
        }
        $hosts = [];
        foreach ($trigger['urls'] as $url) {
            $host = is_string($url) ? WebDomainPolicy::hostOf($url) : null;
            if ($host !== null) {
                $hosts[$host] = true;
            }
        }

        return array_map('strval', array_keys($hosts));
    }
}
