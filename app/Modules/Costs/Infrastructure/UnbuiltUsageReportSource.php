<?php

declare(strict_types=1);

namespace App\Modules\Costs\Infrastructure;

use App\Modules\Costs\Domain\UsageReportSource;
use Carbon\CarbonImmutable;

/**
 * The only adapter in this build. The usage report endpoints need an admin-level key and their
 * request and response shapes are not verified against the live APIs, so no HTTP adapter is written
 * (docs/LIMITATIONS.md). It reports `not_configured` whether or not a key exists, and says which.
 */
final class UnbuiltUsageReportSource implements UsageReportSource
{
    /** @return array{state: 'not_configured', reason: string} */
    public function report(string $provider, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $env = match ($provider) {
            'anthropic' => 'ANTHROPIC_ADMIN_API_KEY',
            'openai' => 'OPENAI_ADMIN_API_KEY',
            default => null,
        };
        $present = $env !== null && is_string(config("orbit.reconcile.keys.{$provider}")) && config("orbit.reconcile.keys.{$provider}") !== '';

        return ['state' => 'not_configured', 'reason' => $present
            ? "{$env} is set, but no usage report adapter is built for {$provider}."
            : ($env === null ? "No usage report source for provider {$provider}." : "{$env} is not set.")];
    }
}
