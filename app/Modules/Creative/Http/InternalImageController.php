<?php

declare(strict_types=1);

namespace App\Modules\Creative\Http;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Creative\Application\AuthorizeImageCall;
use App\Modules\Creative\Application\RecordGeneratedImages;
use App\Modules\Creative\Domain\ImageRefused;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Contracts\ContractViolation;
use App\Modules\Shared\Contracts\ImageRecordPayload;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use JsonException;

/** `image_generate` / `image_edit` support endpoints (docs/API-CONTRACTS.md, "Image tools"); scope `image:generate`. */
final class InternalImageController
{
    private const MAX_BODY_BYTES = 40 * 1024 * 1024;

    public function authorizeCall(Request $request, AuthorizeImageCall $authorize): JsonResponse
    {
        $data = $request->validate([
            'operation' => ['required', Rule::in(['image.generate', 'image.edit'])],
            'model' => ['required', 'string', 'max:64'],
            'size' => ['required', 'string', 'max:16'],
            'quality' => ['required', Rule::in(['low', 'medium', 'high', 'xhigh', 'max'])],
            'background' => ['required', Rule::in(['transparent', 'opaque', 'auto'])],
            'n' => ['required', 'integer', 'min:1', 'max:3'],
            'prompt_chars' => ['required', 'integer', 'min:1', 'max:32000'],
            'reference_asset_ids' => ['nullable', 'array', 'max:16'],
            'reference_asset_ids.*' => ['uuid'],
            'mask_asset_id' => ['nullable', 'uuid'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:255'],
        ]);
        try {
            return ApiResponse::ok($authorize->handle(AuthenticateCapabilityToken::claims($request), $data));
        } catch (ImageRefused $e) {
            return self::refused($e);
        }
    }

    /** `POST /images/release {idempotency_key}`: the call that was authorized will not be recorded (nothing was billed). */
    public function release(Request $request, AuthorizeImageCall $authorize): JsonResponse
    {
        $data = $request->validate(['idempotency_key' => ['required', 'string', 'min:8', 'max:255']]);
        try {
            return ApiResponse::ok(['released' => $authorize->release(AuthenticateCapabilityToken::claims($request), $data['idempotency_key'])]);
        } catch (ImageRefused $e) {
            return self::refused($e);
        }
    }

    public function record(Request $request, RecordGeneratedImages $record): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return ApiResponse::error('payload_too_large', 'The body is over 40 MB.', 413);
        }
        try {
            $body = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($body)) {
                throw new JsonException('not an object');
            }
            $payload = ImageRecordPayload::fromArray($body);
        } catch (JsonException) {
            return ApiResponse::error('invalid_input', 'The body must be a JSON object.', 422);
        } catch (ContractViolation $e) {
            return ApiResponse::error('invalid_input', $e->getMessage(), 422);
        }
        if ($key !== $payload->idempotencyKey) {
            return ApiResponse::error('invalid_input', 'The Idempotency-Key header must equal the body\'s idempotency_key.', 422);
        }
        try {
            $r = $record->handle(AuthenticateCapabilityToken::claims($request), $payload);
        } catch (ImageRefused $e) {
            return self::refused($e);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }

        return ApiResponse::ok($r['body'], $r['status']);
    }

    /** The bytes of one approved image asset, for an `authorize` answer's signed URL (bearer token and signature both required). */
    public function reference(Request $request, string $asset): Response|JsonResponse
    {
        $claims = AuthenticateCapabilityToken::claims($request);
        if (strtolower((string) $request->query('step')) !== $claims->stepId) {
            return ApiResponse::error('forbidden', 'The URL was issued for another step.', 403);
        }
        $row = ClientAsset::query()->where('kind', 'image')->where('status', 'approved')->find(strtolower($asset));
        if (! $row instanceof ClientAsset || $row->getAttribute('client_id') !== $claims->clientId?->value) {
            return ApiResponse::error('asset_not_found', 'Asset not found.', 404);
        }
        $bytes = Storage::disk('local')->get((string) $row->getAttribute('storage_key'));
        if (! is_string($bytes) || hash('sha256', $bytes) !== $row->getAttribute('sha256')) {
            return ApiResponse::error('asset_unavailable', 'The asset file is missing or does not match its hash.', 410);
        }

        return new Response($bytes, 200, ['Content-Type' => (string) $row->getAttribute('mime'), 'X-Content-SHA256' => (string) $row->getAttribute('sha256'), 'Cache-Control' => 'no-store']);
    }

    private static function refused(ImageRefused $e): JsonResponse
    {
        $r = ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        if ($e->details !== []) {
            $r->setData(['ok' => false, 'data' => null, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
        }

        return $r;
    }
}
