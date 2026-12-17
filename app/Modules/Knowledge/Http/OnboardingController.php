<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Application\ClientMemory;
use App\Modules\Knowledge\Application\DecideProposals;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Knowledge\Application\StartOnboarding;
use App\Modules\Knowledge\Domain\ProposalRefused;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Owner-only onboarding endpoints (p2.onboarding, docs/API-CONTRACTS.md section A): start W1, decide
 * proposed facts in bulk, reject a proposed brand kit. Approving a kit is the existing
 * `POST /clients/{client}/brand-kits/{kit}/approve`. All need `control-ai` and `manage-clients`,
 * an `Idempotency-Key`, and are limited by the user's own database scope.
 */
final readonly class OnboardingController
{
    public function __construct(private MemoryWrites $writes) {}

    public function start(Request $request, string $client, StartOnboarding $start): JsonResponse
    {
        $model = $this->authorize($client);
        $key = $this->key($request);
        $data = $request->validate([
            'urls' => ['sometimes', 'array', 'max:5'], 'urls.*' => ['string', 'max:2048'],
            'document_ids' => ['sometimes', 'array', 'max:20'], 'document_ids.*' => ['uuid'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if (array_diff(array_keys($request->all()), ['urls', 'document_ids', 'note']) !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys.']]);
        }
        $user = $request->user();
        assert($user instanceof User);

        try {
            /** @var list<string> $urls */
            $urls = array_values($data['urls'] ?? []);
            /** @var list<string>|null $documents */
            $documents = isset($data['document_ids']) ? array_values($data['document_ids']) : null;
            $note = isset($data['note']) && is_string($data['note']) && $data['note'] !== '' ? $data['note'] : null;
            $result = $start->handle($model, $user, $urls, $documents, $note, $key);
        } catch (ProposalRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }

        return ApiResponse::ok(['run_id' => $result['run']->id, 'status' => $result['run']->status, 'definition_key' => StartOnboarding::DEFINITION], $result['created'] ? 201 : 200);
    }

    public function decideFacts(Request $request, string $client, DecideProposals $decide): JsonResponse
    {
        $this->authorize($client);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['nullable', 'string', 'max:500', 'required_if:decision,reject'],
            'items' => ['required', 'array', 'min:1', 'max:'.DecideProposals::MAX_ITEMS],
            'items.*' => ['array:id,expected_version'],
            'items.*.id' => ['required', 'uuid', 'distinct:strict'],
            'items.*.expected_version' => ['required', 'integer', 'min:1'],
        ]);
        if (array_diff(array_keys($request->all()), ['decision', 'reason', 'items']) !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys.']]);
        }
        /** @var list<array{id: string, expected_version: int}> $items */
        $items = array_values(array_map(fn (array $i): array => ['id' => strtolower((string) $i['id']), 'expected_version' => (int) $i['expected_version']], $data['items']));
        $reason = isset($data['reason']) && is_string($data['reason']) ? trim($data['reason']) : null;
        $actor = (string) $request->user()?->getAuthIdentifier();

        return $this->write($request, $client, 'fact:bulk-decision', ['decision' => $data['decision'], 'reason' => $reason, 'items' => $items],
            fn (): array => $decide->handle(strtolower($client), $actor, (string) $data['decision'], $items, $reason));
    }

    public function rejectKit(Request $request, string $client, string $kit, ClientMemory $memory): JsonResponse
    {
        $this->authorize($client);
        $data = $request->validate(['reason' => ['required', 'string', 'min:1', 'max:500'], 'expected_version' => ['required', 'integer', 'min:1']]);
        if (array_diff(array_keys($request->all()), ['reason', 'expected_version']) !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys.']]);
        }
        $actor = (string) $request->user()?->getAuthIdentifier();

        return $this->write($request, $client, 'brand_kit:reject:'.strtolower($kit), $data,
            fn (): array => ['brand_kit' => $memory->reject(strtolower($client), strtolower($kit), $actor, 'brand_kit', trim((string) $data['reason']), (int) $data['expected_version'])]);
    }

    private function authorize(string $client): Client
    {
        $model = Client::query()->findOrFail(strtolower($client));
        Gate::authorize('view', $model);
        Gate::authorize('manage-clients');
        Gate::authorize('control-ai');

        return $model;
    }

    private function key(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }

        return $key;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  \Closure(): array<string, mixed>  $work
     */
    private function write(Request $request, string $client, string $operation, array $input, \Closure $work): JsonResponse
    {
        try {
            $result = $this->writes->run(strtolower($client), (string) $request->user()?->getAuthIdentifier(), $operation, (string) $request->header('Idempotency-Key'), $input, $work);
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? 201 : 200);
    }
}
