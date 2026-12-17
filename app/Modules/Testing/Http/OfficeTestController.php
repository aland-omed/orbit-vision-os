<?php

declare(strict_types=1);

namespace App\Modules\Testing\Http;

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Testing\Application\DriveOfficeTest;
use App\Modules\Testing\Domain\OfficeTestRefused;
use App\Modules\Testing\TestingServiceProvider;
use App\Modules\Workflows\Domain\IllegalTransition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

/**
 * `POST /api/v1/testing/office` (docs/API-CONTRACTS.md A.1): owner session, CSRF (the `web`
 * group), an `Idempotency-Key`. The same key with the same body replays the first answer; with a
 * different body it is refused. Answers are kept for a day in the cache, and every action is also
 * idempotent on the engine's own rows.
 */
final class OfficeTestController
{
    public const ACTIONS = ['run.create', 'step.queue', 'step.start', 'tool.invoke', 'step.block', 'step.complete', 'handoff.create', 'run.complete', 'run.cancel'];

    private const REPLAY_TTL_SECONDS = 86_400;

    public function __invoke(Request $request, DriveOfficeTest $drive): JsonResponse
    {
        // Defence in depth: a cached route table must not open the endpoint either.
        if (! TestingServiceProvider::enabled(app())) {
            return ApiResponse::error('not_found', 'Not found.', 404);
        }
        $user = $request->user();
        if (! $user instanceof User || $user->role_rbac !== Role::Owner) {
            return ApiResponse::error('forbidden', 'This action is not allowed for your role.', 403);
        }
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            return new JsonResponse(['ok' => false, 'data' => null, 'error' => [
                'code' => 'invalid_input',
                'message' => 'An Idempotency-Key header of 1 to 255 characters is required.',
                'fields' => ['idempotency_key' => ['required']],
            ]], 422);
        }

        $input = $this->validated($request);
        $hash = hash('sha256', (string) json_encode(self::sorted($input), JSON_THROW_ON_ERROR));
        $slot = 'testing-office:'.hash('sha256', $key);

        /** @var JsonResponse */
        return Cache::lock("{$slot}:lock", 30)->block(10, function () use ($slot, $hash, $input, $key, $user, $drive): JsonResponse {
            $stored = Cache::get($slot);
            if (is_array($stored)) {
                if (! hash_equals((string) $stored['hash'], $hash)) {
                    return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
                }

                return new JsonResponse($stored['body'], (int) $stored['status']);
            }

            try {
                $response = ApiResponse::ok($drive->handle($input, $key, $user)->toArray(), 201);
            } catch (OfficeTestRefused $e) {
                $response = ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
            } catch (InvalidArgumentException $e) {
                $response = ApiResponse::error('refused', $e->getMessage(), 409);
            } catch (IllegalTransition|LogicException $e) {
                $response = ApiResponse::error('illegal_transition', $e->getMessage(), 409);
            }
            Cache::put($slot, ['hash' => $hash, 'status' => $response->getStatusCode(), 'body' => $response->getData(true)], self::REPLAY_TTL_SECONDS);

            return $response;
        });
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $action = $request->validate(['action' => ['required', 'string', Rule::in(self::ACTIONS)]])['action'];
        $uuid = ['required', 'uuid'];
        $rules = match ($action) {
            'run.create' => [],
            'step.queue' => ['run_id' => $uuid, 'step' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,63}$/']],
            'step.start' => ['step_id' => $uuid, 'model' => ['nullable', 'string', 'regex:/^claude-[a-z0-9.-]{1,64}$/']],
            'tool.invoke' => ['step_id' => $uuid, 'tool' => ['required', 'string', 'regex:/^[A-Za-z0-9_.:-]{1,128}$/'], 'ok' => ['nullable', 'boolean'], 'duration_ms' => ['nullable', 'integer', 'min:0', 'max:3600000']],
            'step.block' => ['step_id' => $uuid, 'reason_code' => ['required', Rule::in(DriveOfficeTest::BLOCK_REASONS)], 'summary' => ['nullable', 'string', 'min:1', 'max:200']],
            'step.complete' => ['step_id' => $uuid, 'summary_for_next_role' => ['nullable', 'string', 'min:1', 'max:4000'], 'note' => ['nullable', 'string', 'min:1', 'max:500']],
            'handoff.create' => ['from_step_id' => $uuid, 'to_step_id' => $uuid],
            'run.complete', 'run.cancel' => ['run_id' => $uuid],
            default => throw ValidationException::withMessages(['action' => ['Unknown action.']]),
        };

        return ['action' => $action] + $request->validate($rules);
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function sorted(array $value): array
    {
        ksort($value);

        return $value;
    }
}
