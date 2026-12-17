<?php

declare(strict_types=1);

/**
 * Platform app credentials (p6.integrations). Read from the environment only; never logged,
 * returned or passed into prompts. A missing value puts every account of that app in labelled
 * test mode (docs/PRINCIPLES.md rule 8).
 */
return [
    'graph_version' => env('META_GRAPH_VERSION', 'v23.0'),
    'redirect_uri' => env('INTEGRATIONS_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/v1/integrations/oauth/callback'),
    'ads_writes_live' => (bool) env('ORBIT_ADS_WRITES_LIVE', false),
    'apps' => [
        'meta' => ['client_id' => env('META_APP_ID'), 'client_secret' => env('META_APP_SECRET')],
        'tiktok' => ['client_id' => env('TIKTOK_CLIENT_KEY'), 'client_secret' => env('TIKTOK_CLIENT_SECRET')],
        'youtube' => ['client_id' => env('GOOGLE_CLIENT_ID'), 'client_secret' => env('GOOGLE_CLIENT_SECRET')],
        'google_ads' => ['client_id' => env('GOOGLE_CLIENT_ID'), 'client_secret' => env('GOOGLE_CLIENT_SECRET'), 'developer_token' => env('GOOGLE_ADS_DEVELOPER_TOKEN')],
    ],
];
