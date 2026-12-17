<?php

declare(strict_types=1);

/*
 * Web domain allowlist for `web_fetch` (docs/TOOL-PERMISSIONS.md, "Web domain policy"), served to the
 * agent's policy gate by `GET /internal/v1/policy/state` and re-checked by Laravel when a fetch is
 * recorded (`POST /internal/v1/research/fetch`). Only the domains that document names:
 * "official platform help centers" are not named there and are not listed. Client-declared domains
 * are added per client once clients can declare them. Lowercase hostnames, no scheme.
 */
return [
    'domains' => [
        'gov.krd',
        'kurdistan24.net',
        'rudaw.net',
        '964media.com',
        'shafaq.com',
    ],

    // Trust tier recorded on `research_sources` rows (p1.roles_v0): the KRG government portal is
    // the official source; the four news outlets are press. A domain without a tier is `other`.
    'trust_tiers' => [
        'gov.krd' => 'official',
        'kurdistan24.net' => 'press',
        'rudaw.net' => 'press',
        '964media.com' => 'press',
        'shafaq.com' => 'press',
    ],

    // At most this many recorded fetches per step (409 `fetch_limit`).
    'max_fetches_per_step' => 60,

    // `web_search` provider (docs/DECISIONS.md, p1.roles_v0): the Brave Search API is designated;
    // no adapter is built, so `POST /internal/v1/research/search` answers 409 `not_configured`
    // in every case. Only the key's presence is ever read, never its value.
    'search' => [
        'provider' => env('ORBIT_SEARCH_PROVIDER'),
        'key_present' => is_string(env('BRAVE_SEARCH_API_KEY')) && env('BRAVE_SEARCH_API_KEY') !== '',
    ],
];
