<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Http;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Knowledge\Application\ProposeFromStep;
use App\Modules\Knowledge\Domain\ProposalRefused;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Knowledge\Infrastructure\ClientDocument;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Role-step tools of the client onboarding workflow (p2.onboarding, docs/API-CONTRACTS.md section B):
 * `knowledge_propose_fact` and `knowledge_propose_brand_kit` (`knowledge:propose`), `document_read`
 * (`knowledge:read`). The capability middleware set the token's database scope, so RLS limits every
 * read and write to the token's client. A proposal is never an approval.
 */
final class InternalOnboardingController
{
    public const MAX_TEXT_CHARS = 100_000;

    public function proposeFact(Request $request, ProposeFromStep $propose): JsonResponse
    {
        $key = self::idempotencyKey($request);
        $data = $request->validate([
            'subject' => ['required', 'string', 'min:1', 'max:160'],
            'attribute' => ['required', 'string', 'min:1', 'max:100'],
            'value' => ['required'],
            'locale' => ['required', Rule::in(['en', 'ckb', 'ar'])],
            'source' => ['required', 'array:kind,id'],
            'source.kind' => ['required', Rule::in(['document', 'source'])],
            'source.id' => ['required', 'uuid'],
            'locator' => ['nullable', 'string', 'max:100'],
        ]);
        if (array_diff(array_keys($request->all()), ['subject', 'attribute', 'value', 'locale', 'source', 'locator']) !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys.']]);
        }
        if (strlen(json_encode($data['value'], JSON_THROW_ON_ERROR)) > 20000) {
            throw ValidationException::withMessages(['value' => ['Fact values may contain at most 20 KB.']]);
        }
        if ($data['attribute'] === 'price') {
            $request->validate(['value' => ['required', 'array:amount,currency'], 'value.amount' => ['required', 'regex:/^\d+(\.\d{1,6})?$/'], 'value.currency' => ['required', 'regex:/^[A-Z]{3}$/']]);
        }

        try {
            /** @var array{subject: string, attribute: string, value: mixed, locale: string, source: array{kind: string, id: string}, locator?: string|null} $data */
            $result = $propose->fact(AuthenticateCapabilityToken::claims($request), $data, $key);
        } catch (ProposalRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }

        // A fact already proposed from the same source is returned as it is (200), not created again.
        return ApiResponse::ok($result['data'], $result['created'] && ($result['data']['duplicate'] ?? false) !== true ? 201 : 200);
    }

    public function proposeBrandKit(Request $request, ProposeFromStep $propose): JsonResponse
    {
        $key = self::idempotencyKey($request);
        $data = $request->validate([
            'colors' => ['required', 'array', 'min:1', 'max:20'], 'colors.*' => ['string', 'regex:/^#[a-fA-F0-9]{6}$/'],
            'typography' => ['required', 'array', 'min:1', 'max:20'], 'typography.*' => ['string', 'max:200'],
            'tone' => ['required', 'string', 'max:4000'],
            'restrictions' => ['present', 'array', 'max:30'], 'restrictions.*' => ['string', 'max:500'],
            'disclaimers' => ['present', 'array', 'max:30'], 'disclaimers.*' => ['string', 'max:500'],
            'languages' => ['required', 'array', 'min:1', 'max:3'], 'languages.*' => ['distinct', Rule::in(['en', 'ckb', 'ar'])],
        ]);
        if (array_diff(array_keys($request->all()), array_keys($data)) !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys; logos are attached by a person.']]);
        }
        foreach (['colors', 'typography'] as $field) {
            if (array_is_list($data[$field])) {
                throw ValidationException::withMessages([$field => ['Provide a named object, not a list.']]);
            }
            foreach (array_keys($data[$field]) as $name) {
                if (! is_string($name) || preg_match('/^[a-z][a-z0-9_-]{0,39}$/', $name) !== 1) {
                    throw ValidationException::withMessages([$field => ['Use short named keys.']]);
                }
            }
        }

        try {
            /** @var array{colors: array<string, string>, typography: array<string, string>, tone: string, restrictions: list<string>, disclaimers: list<string>, languages: list<string>} $data */
            $result = $propose->brandKit(AuthenticateCapabilityToken::claims($request), $data, $key);
        } catch (ProposalRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? 201 : 200);
    }

    /** `document_read` listing: the client's documents, newest first, without text. */
    public function documents(): JsonResponse
    {
        $rows = ClientDocument::query()->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get();

        return ApiResponse::ok(['documents' => array_values($rows->map(fn (ClientDocument $d): array => self::summary($d))->all())]);
    }

    /** `document_read` of one document: its extracted text (untrusted, up to 100,000 characters). */
    public function document(string $document): JsonResponse
    {
        $doc = ClientDocument::query()->find(strtolower($document));
        if (! $doc instanceof ClientDocument) {
            return ApiResponse::error('not_found', 'Document not found.', 404);
        }
        $textAssetId = $doc->getAttribute('text_asset_id');
        $asset = is_string($textAssetId) ? ClientAsset::query()->where('kind', 'extracted_text')->where('id', $textAssetId)->first() : null;
        $path = $asset === null ? null : Storage::disk('local')->path((string) $asset->getAttribute('storage_key'));
        if ($asset === null || $path === null || ! is_file($path) || hash_file('sha256', $path) !== $asset->getAttribute('sha256')) {
            return ApiResponse::error('no_text', 'This document has no readable extracted text ('.$doc->getAttribute('status').').', 409);
        }
        $text = (string) file_get_contents($path);
        $truncated = mb_strlen($text) > self::MAX_TEXT_CHARS;

        return ApiResponse::ok(['document' => self::summary($doc) + [
            'source_ref' => 'document:'.$doc->getKey(),
            'text' => $truncated ? mb_substr($text, 0, self::MAX_TEXT_CHARS) : $text,
            'text_truncated' => $truncated,
            'text_sha256' => $asset->getAttribute('sha256'),
        ]]);
    }

    /** @return array<string, mixed> */
    private static function summary(ClientDocument $d): array
    {
        $created = $d->getAttribute('created_at');

        return ['id' => $d->getKey(), 'title' => $d->getAttribute('title'), 'kind' => $d->getAttribute('kind'), 'locale' => $d->getAttribute('locale'),
            'status' => $d->getAttribute('status'), 'has_text' => $d->getAttribute('text_asset_id') !== null, 'created_at' => $created instanceof \DateTimeInterface ? $created->format('Y-m-d\TH:i:s.u\Z') : null];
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
