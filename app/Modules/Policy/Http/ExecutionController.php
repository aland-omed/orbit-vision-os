<?php

declare(strict_types=1);

namespace App\Modules\Policy\Http;

use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Throwable;

final class ExecutionController
{
    public function __invoke(): JsonResponse
    {
        Gate::authorize(Permission::ControlAi->value);
        $mode = (string) config('orbit.execution_mode');
        $ready = false;
        $reason = $mode === 'subscription_only' ? 'subscription_not_verified' : 'execution_disabled';
        if (($mode === 'api' && config('orbit.billing.providers.anthropic') === true)
            || ($mode === 'subscription_only' && config('orbit.native_subscriptions_enabled') === true)) {
            try {
                $response = Http::withToken((string) config('orbit.service_token'))->timeout(3)
                    ->get(rtrim((string) config('orbit.agent_service_url'), '/').'/health');
                $ready = $response->successful() && $response->json('execution.mode') === $mode
                    && $response->json('execution.ready') === true
                    && ($mode !== 'subscription_only' || $response->json('execution.authentication') === 'native_subscription');
                $reason = $ready ? null : 'agent_mode_unavailable';
            } catch (Throwable) {
                $reason = 'agent_unreachable';
            }
        }

        return ApiResponse::ok([
            'mode' => in_array($mode, ['subscription_only', 'api', 'unavailable'], true) ? $mode : 'unavailable',
            'ready' => $ready,
            'authentication' => $ready ? ($mode === 'subscription_only' ? 'native_subscription' : 'api_key_configured') : 'unverified',
            'separately_billable' => $mode === 'api' && config('orbit.billing.providers.anthropic') === true,
            'reason' => $reason,
            'subscription_limits' => null,
            'last_error' => DirectorTurn::query()->where('user_id', Auth::id())->whereNotNull('error')->latest()->first()?->error,
            'agency_monthly_ceiling_usd' => (string) config('orbit.budgets.agency_monthly_usd'),
        ]);
    }
}
