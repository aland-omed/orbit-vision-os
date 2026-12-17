<?php

declare(strict_types=1);

namespace App\Modules\Director\Http;

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Director\Application\InterruptDirectorTurn;
use App\Modules\Director\Application\StartDirectorTurn;
use App\Modules\Director\Domain\TurnRefused;
use App\Modules\Director\Infrastructure\DirectorTurn;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The Director chat (docs/API-CONTRACTS.md section A): `view-office`, session auth, CSRF through
 * `web`, the user's RLS scope (client visibility and `app.user_id`).
 */
final class DirectorController
{
    public const TEXT_MAX = 4000;

    public const ATTACHMENTS_MAX = 5;

    public function start(Request $request, StartDirectorTurn $start): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        if (config('orbit.execution_mode') === 'subscription_only') {
            Gate::authorize(Permission::ControlAi->value);
        }
        $user = self::user($request);
        $key = self::idempotencyKey($request);
        $data = $request->validate([
            'text' => ['required', 'string', 'min:1', 'max:'.self::TEXT_MAX],
            'attachments' => ['nullable', 'array', 'list', 'max:'.self::ATTACHMENTS_MAX],
            'attachments.*' => ['array:type,id'],
            'attachments.*.type' => ['required', 'string', 'in:client,run,step,approval'],
            'attachments.*.id' => ['required', 'uuid'],
        ]);
        $text = (string) $data['text'];
        if (trim($text) === '') {
            throw ValidationException::withMessages(['text' => ['The text must not be blank.']]);
        }
        $attachments = [];
        foreach ($data['attachments'] ?? [] as $i => $attachment) {
            $type = (string) $attachment['type'];
            $id = strtolower((string) $attachment['id']);
            // Visible under the user's own scope (RLS), or refused.
            $exists = match ($type) {
                'client' => Client::query()->whereKey($id)->exists(),
                'run' => WorkflowRun::query()->whereKey($id)->exists(),
                'step' => RunStep::query()->whereKey($id)->exists(),
                default => Approval::query()->whereKey($id)->exists(),
            };
            if (! $exists) {
                throw ValidationException::withMessages(["attachments.{$i}.id" => ['This item does not exist or is not visible to you.']]);
            }
            $attachments[] = ['type' => $type, 'id' => $id];
        }

        try {
            $result = $start->handle($user, $text, $attachments, $key);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        } catch (TurnRefused $e) {
            return self::refused($e);
        }

        return ApiResponse::ok(['turn' => $result['turn']->present()], $result['created'] ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $user = self::user($request);
        $data = $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $turns = DirectorTurn::query()->where('user_id', $user->id)->latest('created_at')->orderByDesc('id')
            ->limit((int) ($data['limit'] ?? 20))->get();

        return ApiResponse::ok(['turns' => array_values($turns->map(fn (DirectorTurn $t): array => $t->present())->all())]);
    }

    public function interrupt(Request $request, InterruptDirectorTurn $interrupt): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $user = self::user($request);
        self::idempotencyKey($request);
        $data = $request->validate(['turn_id' => ['nullable', 'uuid']]);

        try {
            return ApiResponse::ok($interrupt->handle($user, isset($data['turn_id']) ? (string) $data['turn_id'] : null));
        } catch (TurnRefused $e) {
            return self::refused($e);
        }
    }

    public static function refused(TurnRefused $e): JsonResponse
    {
        $response = ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        if ($e->extra !== []) {
            $body = $response->getData(true);
            $body['error'] += $e->extra;
            $response->setData($body);
        }

        return $response;
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }

    private static function idempotencyKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }

        return $key;
    }
}
