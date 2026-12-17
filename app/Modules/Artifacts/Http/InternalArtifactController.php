<?php

declare(strict_types=1);

namespace App\Modules\Artifacts\Http;

use App\Modules\Artifacts\Application\SubmitArtifact;
use App\Modules\Artifacts\Application\WriteArtifact;
use App\Modules\Artifacts\Domain\ArtifactKinds;
use App\Modules\Artifacts\Domain\ArtifactRefused;
use App\Modules\Artifacts\Domain\ArtifactStatus;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;

/**
 * `artifact_write`, `artifact_read` and the role steps' `approval_request` (docs/API-CONTRACTS.md
 * section B). The capability middleware validated the token's scope and set its database scope,
 * so RLS limits every read and write to the token's client.
 */
final class InternalArtifactController
{
    public function store(Request $request, WriteArtifact $write): JsonResponse
    {
        $key = self::idempotencyKey($request);
        $body = self::objectBody($request);
        $extra = array_diff(array_keys(get_object_vars($body)), ['kind', 'title', 'content', 'parent_id']);
        if ($extra !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys: '.implode(', ', $extra).'.']]);
        }
        $request->validate([
            'kind' => ['required', 'string', Rule::in(ArtifactKinds::ALL)],
            'title' => ['required', 'string', 'min:1', 'max:200'],
            'parent_id' => ['nullable', 'uuid'],
        ]);
        if (! isset($body->content) || ! $body->content instanceof stdClass) {
            throw ValidationException::withMessages(['content' => ['content must be a JSON object.']]);
        }
        $parent = $body->parent_id ?? null;

        try {
            $result = $write->handle(AuthenticateCapabilityToken::claims($request), (string) $body->kind, (string) $body->title, $body->content, is_string($parent) ? $parent : null, $key);
        } catch (ArtifactRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }

        return ApiResponse::ok(['artifact' => $result['artifact']->toTool(false)], $result['status']);
    }

    public function show(string $artifact): JsonResponse
    {
        $row = Artifact::query()->find(strtolower($artifact));

        return $row instanceof Artifact
            ? ApiResponse::ok(['artifact' => $row->toTool(true)])
            : ApiResponse::error('not_found', 'Artifact not found.', 404);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'run_id' => ['nullable', 'uuid'],
            'kind' => ['nullable', 'string', Rule::in(ArtifactKinds::ALL)],
            'status' => ['nullable', 'string', Rule::enum(ArtifactStatus::class)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $query = Artifact::query()->orderByDesc('created_at')->orderByDesc('id')->limit((int) ($data['limit'] ?? 20));
        foreach (['run_id', 'kind', 'status'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $query->where($field, $field === 'run_id' ? strtolower($data[$field]) : $data[$field]);
            }
        }

        return ApiResponse::ok(['artifacts' => array_values($query->get()->map(fn (Artifact $a): array => $a->toTool(false))->all())]);
    }

    public function submit(Request $request, string $artifact, SubmitArtifact $submit): JsonResponse
    {
        $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        if (! Str::isUuid($artifact)) {
            return ApiResponse::error('not_found', 'Artifact not found.', 404);
        }
        try {
            return ApiResponse::ok($submit->handle(AuthenticateCapabilityToken::claims($request), $artifact));
        } catch (ArtifactRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }
    }

    private static function idempotencyKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }

        return $key;
    }

    /** The JSON body decoded with objects, so `{}` content stays an object. */
    private static function objectBody(Request $request): stdClass
    {
        try {
            $body = json_decode($request->getContent(), false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['body' => ['The body must be a JSON object.']]);
        }
        if (! $body instanceof stdClass) {
            throw ValidationException::withMessages(['body' => ['The body must be a JSON object.']]);
        }

        return $body;
    }
}
