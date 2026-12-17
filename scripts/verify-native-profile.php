<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

// CLI-only launch guard. Laravel/provider clients load their own configuration;
// this script never reads credential files or returns tokens/configuration values.
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $response = Http::withToken((string) config('orbit.service_token'))
        ->timeout(5)->get(rtrim((string) config('orbit.agent_service_url'), '/').'/health');
    exit($response->successful() && $response->json('execution.mode') === 'subscription_only' ? 0 : 1);
} catch (Throwable) {
    exit(1);
}
