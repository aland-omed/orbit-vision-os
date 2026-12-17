<?php

declare(strict_types=1);

namespace App\Modules\Policy\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Events\Application\GetDashboardCounters;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Application\SetClientAiPaused;
use App\Modules\Policy\Domain\OwnerUrls;
use App\Modules\Shared\Contracts\PolicyStatePayload;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * `GET /internal/v1/policy/state` for the agent's policy gate (docs/API-CONTRACTS.md section C.1),
 * and the owner's per-client pause (`POST /api/v1/clients/{id}/pause|resume`, `control-ai`).
 */
final class PolicyController
{
    public const MAX_DOMAINS = 500;

    public function state(Request $request): JsonResponse
    {
        $clientPaused = false;
        $service = $request->attributes->get(AuthenticateCapabilityOrServiceToken::SERVICE_ATTRIBUTE) === true;
        $claims = $service ? null : AuthenticateCapabilityToken::claims($request);
        if ($claims !== null && $claims->clientId !== null) {
            // Under the token's client scope (RLS): the token's own client row only.
            $clientPaused = Client::query()->whereKey($claims->clientId->value)->whereNotNull('ai_paused_at')->exists();
        }
        $domains = [];
        foreach ((array) config('orbit.research_sources.domains', []) as $domain) {
            if (is_string($domain) && $domain !== '') {
                $domains[] = strtolower($domain);
            }
        }

        // Hosts the owner named when starting this token's onboarding run (p2.onboarding): this run only.
        if ($claims !== null && $claims->runId !== null) {
            foreach (OwnerUrls::hosts(WorkflowRun::query()->find($claims->runId)?->trigger) as $host) {
                $domains[] = $host;
            }
        }

        // Checked against the shared contract before it is sent; a bad configured domain is a bug.
        return ApiResponse::ok(PolicyStatePayload::fromArray([
            'ai_paused' => GetDashboardCounters::aiPaused(),
            'client_paused' => $clientPaused,
            // Clients cannot declare domains yet; the allowlist is the configured one.
            'web_domains' => array_slice(array_values(array_unique($domains)), 0, self::MAX_DOMAINS),
        ])->toArray());
    }

    public function pause(Request $request, string $client, SetClientAiPaused $set): JsonResponse
    {
        return $this->set($request, $client, true, $set);
    }

    public function resume(Request $request, string $client, SetClientAiPaused $set): JsonResponse
    {
        return $this->set($request, $client, false, $set);
    }

    private function set(Request $request, string $client, bool $paused, SetClientAiPaused $set): JsonResponse
    {
        Gate::authorize(Permission::ControlAi->value);
        $user = $request->user();
        assert($user instanceof User);
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }
        // Visible under the user's own scope, or not found.
        if (! Client::query()->whereKey(strtolower($client))->exists()) {
            return ApiResponse::error('not_found', 'Not found.', 404);
        }
        $changed = $set->handle(strtolower($client), $paused, $user);

        return ApiResponse::ok(['client_id' => strtolower($client), 'ai_paused' => $paused, 'changed' => $changed]);
    }
}
