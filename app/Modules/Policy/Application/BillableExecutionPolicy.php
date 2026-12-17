<?php

declare(strict_types=1);

namespace App\Modules\Policy\Application;

use InvalidArgumentException;

/** Credentials and service readiness never authorize a separately billed execution. */
final class BillableExecutionPolicy
{
    public function assertEnabled(string $provider): void
    {
        if (config('orbit.execution_mode') === 'subscription_only' && config('orbit.native_subscriptions_enabled') === true
            && in_array($provider, ['anthropic', 'codex'], true)) {
            return;
        }
        $provider = $provider === 'codex' ? 'openai' : $provider;
        if (config('orbit.execution_mode') !== 'api' || ! in_array($provider, ['anthropic', 'openai'], true) || config("orbit.billing.providers.{$provider}") !== true) {
            throw new InvalidArgumentException('Separately billed provider execution is disabled; explicit owner configuration is required.');
        }
    }
}
