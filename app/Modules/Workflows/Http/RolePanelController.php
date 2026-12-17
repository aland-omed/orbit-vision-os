<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Domain\DataScope;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Testing\TestingServiceProvider;
use App\Modules\Workflows\Application\AskRole;
use App\Modules\Workflows\Application\GetRolePanel;
use App\Modules\Workflows\Domain\AskUnavailable;
use App\Modules\Workflows\Domain\InvalidPanelCursor;
use App\Modules\Workflows\Domain\RoleCatalog;
use App\Modules\Workflows\Domain\StepNotInPanel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The agent panel: `GET /api/v1/roles/{key}` (`view-office`) and "Ask this role",
 * `POST /api/v1/roles/{key}/ask` (`control-ai`, CSRF through the `web` group, `Idempotency-Key`).
 * docs/API-CONTRACTS.md section A.
 */
final class RolePanelController
{
    public function show(Request $request, string $key, GetRolePanel $panel, AskRole $ask, DatabaseScope $scope): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $role = RoleCatalog::find($key);
        if ($role === null) {
            return ApiResponse::error('not_found', 'Not found.', 404);
        }
        $input = $request->validate([
            'client' => ['nullable', 'uuid'],
            'tab' => ['nullable', 'string', Rule::in(GetRolePanel::TABS)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.GetRolePanel::MAX_LIMIT],
            'before' => ['nullable', 'uuid'],
            'step' => ['nullable', 'required_if:tab,step', 'uuid'],
        ]);
        $tab = (string) ($input['tab'] ?? 'now');
        if ($tab === 'cost') {
            Gate::authorize(Permission::ViewCosts->value);
        }

        $focus = null;
        if (isset($input['client'])) {
            // Visible under the user's own scope, or it does not exist for them.
            $client = Client::query()->find(strtolower((string) $input['client']));
            if (! $client instanceof Client) {
                return ApiResponse::error('not_found', 'Not found.', 404);
            }
            $focus = ClientId::fromString($client->id);
        }

        $read = fn (): array => $panel->handle(
            role: $role,
            ask: $ask->availability($role['key']),
            tab: $tab,
            focus: $focus,
            // Office e2e data (testing_* runs) shows only where the office test endpoint exists.
            includeTesting: TestingServiceProvider::enabled(app()),
            limit: (int) ($input['limit'] ?? GetRolePanel::DEFAULT_LIMIT),
            before: isset($input['before']) ? (string) $input['before'] : null,
            stepId: isset($input['step']) ? (string) $input['step'] : null,
        );

        try {
            // A client focus also narrows the database scope, so row-level security enforces it.
            // A user already in a client scope stays in it (the focus was checked visible above).
            $data = $focus !== null && $scope->scope() !== DataScope::Client
                ? $scope->runAsClient($focus, $read)
                : $read();
        } catch (InvalidPanelCursor $e) {
            throw ValidationException::withMessages(['before' => [$e->getMessage()]]);
        } catch (StepNotInPanel) {
            return ApiResponse::error('not_found', 'Not found.', 404);
        }

        return ApiResponse::ok($data);
    }

    public function ask(Request $request, string $key, AskRole $ask): JsonResponse
    {
        Gate::authorize(Permission::ControlAi->value);
        $user = $request->user();
        assert($user instanceof User);
        if (RoleCatalog::find($key) === null) {
            return ApiResponse::error('not_found', 'Not found.', 404);
        }
        $idempotencyKey = $request->header('Idempotency-Key');
        if (! is_string($idempotencyKey) || $idempotencyKey === '' || strlen($idempotencyKey) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }
        $input = $request->validate([
            'question' => ['required', 'string', 'min:1', 'max:'.AskRole::QUESTION_MAX],
            'client_id' => ['required', 'uuid'],
        ]);
        $client = Client::query()->find(strtolower((string) $input['client_id']));
        if (! $client instanceof Client) {
            throw ValidationException::withMessages(['client_id' => ['No such client.']]);
        }

        try {
            $result = $ask->handle($key, $client, (string) $input['question'], $idempotencyKey, $user);
        } catch (AskUnavailable $e) {
            return new JsonResponse(['ok' => false, 'data' => null, 'error' => [
                'code' => 'ask_unavailable', 'message' => $e->getMessage(), 'reason_code' => $e->reason->value,
            ]], 409);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }

        return ApiResponse::ok(['run_id' => $result['run']->id, 'step_id' => $result['step']->id], 201);
    }
}
