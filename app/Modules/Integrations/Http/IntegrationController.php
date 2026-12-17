<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Integrations\Application\Connections;
use App\Modules\Integrations\Application\IntegrationOverview;
use App\Modules\Integrations\Domain\Platform;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ClientWrites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Owner-only integration reads and writes (docs/API-CONTRACTS.md, "Phase 6"). */
final readonly class IntegrationController
{
    public function __construct(private ClientWrites $http, private Connections $connections, private IntegrationOverview $overview) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('manage-integrations');
        $client = $request->query('client');
        if (is_string($client) && $client !== '') {
            $this->http->authorize($client);
        }

        return ApiResponse::ok($this->overview->handle(is_string($client) && $client !== '' ? strtolower($client) : null));
    }

    public function recordApp(Request $request, string $appKey): JsonResponse
    {
        Gate::authorize('manage-integrations');
        $data = $request->validate([
            'app_id' => ['present', 'nullable', 'string', 'max:128'],
            'review_status' => ['required', Rule::in(['not_created', 'not_submitted', 'in_review', 'approved', 'rejected'])],
            'audit_passed' => ['sometimes', 'boolean'],
        ]);
        if (! in_array($appKey, ['meta', 'tiktok', 'youtube', 'google_ads'], true)) {
            return ApiResponse::error('not_found', 'Unknown platform app.', 404);
        }
        $app = $this->connections->recordAppReview($appKey, $data['app_id'], $data['review_status'], $data['audit_passed'] ?? null, (string) $request->user()?->getAuthIdentifier());

        return ApiResponse::ok(['app_key' => $app->app_key, 'app_id' => $app->app_id, 'review_status' => $app->review_status, 'audit_passed' => $app->audit_passed]);
    }

    public function connect(Request $request, string $client, string $platform): JsonResponse
    {
        Gate::authorize('manage-integrations');
        $this->http->authorize($client, true);
        $p = Platform::tryFrom($platform);
        if ($p === null) {
            return ApiResponse::error('not_found', 'Unknown platform.', 404);
        }
        try {
            return ApiResponse::ok($this->connections->start(strtolower($client), $p, (string) $request->user()?->getAuthIdentifier()));
        } catch (Refusal $e) {
            return ClientWrites::refusal($e);
        }
    }

    public function callback(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('manage-integrations');
        $data = $request->validate(['state' => ['required', 'string', 'max:128'], 'code' => ['required', 'string', 'max:2048']]);
        try {
            $account = $this->connections->complete($data['state'], $data['code'], (string) $request->user()?->getAuthIdentifier());
        } catch (Refusal $e) {
            return ClientWrites::refusal($e);
        }

        return new RedirectResponse('/integrations?connected='.$account->platform);
    }

    public function testAccount(Request $request, string $client, string $platform): JsonResponse
    {
        Gate::authorize('manage-integrations');
        $this->http->authorize($client, true);
        $p = Platform::tryFrom($platform);
        if ($p === null) {
            return ApiResponse::error('not_found', 'Unknown platform.', 404);
        }
        $data = $request->validate(['display_name' => ['required', 'string', 'min:1', 'max:200']]);

        return $this->http->write($request, $client, 'integration:test-account:'.$p->value, $data, fn (): array => ['account' => $this->present($this->connections->createTestAccount(strtolower($client), $p, $data['display_name']))]);
    }

    public function disconnect(Request $request, string $client, string $account): JsonResponse
    {
        Gate::authorize('manage-integrations');
        $this->http->authorize($client, true);
        Client::query()->findOrFail($client);

        return ApiResponse::ok(['account' => $this->present($this->connections->disconnect(strtolower($client), strtolower($account)))]);
    }

    /** @return array<string, mixed> */
    private function present(ConnectedAccount $a): array
    {
        return ['id' => $a->id, 'platform' => $a->platform, 'display_name' => $a->display_name, 'status' => $a->status, 'test_mode' => $a->test_mode];
    }
}
