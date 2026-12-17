<?php

declare(strict_types=1);

namespace App\Modules\Research\Http;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Research\Application\RecordFetch;
use App\Modules\Research\Application\SharedResearchCache;
use App\Modules\Research\Domain\FetchRecord;
use App\Modules\Research\Domain\FetchRefused;
use App\Modules\Shared\Http\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * `web_search` and the `web_fetch` record (docs/API-CONTRACTS.md section B, `web:read`).
 *
 * `web_search` has no provider adapter in this build: after validating the input it always answers
 * 409 `not_configured`, a labelled test mode that never returns results (docs/PRINCIPLES.md rule 8).
 */
final class InternalResearchController
{
    public function search(Request $request): JsonResponse
    {
        $request->validate([
            'query' => ['required', 'string', 'min:1', 'max:400'],
            'k' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);
        $provider = config('orbit.research_sources.search.provider');
        $provider = is_string($provider) && $provider !== '' ? strtolower($provider) : null;
        $configured = $provider !== null && config('orbit.research_sources.search.key_present') === true;

        return new JsonResponse(['ok' => false, 'data' => null, 'error' => [
            'code' => 'not_configured',
            'message' => $configured
                ? 'Web search is in test mode: a provider key is set, but no search adapter is built yet. No results are returned.'
                : 'Web search is in test mode: no search provider is configured. No results are returned.',
            'reason' => $configured ? 'adapter_not_built' : 'no_search_provider',
            'provider' => $provider,
            'test_mode' => true,
        ]], 409);
    }

    public function fetch(Request $request, RecordFetch $record, SharedResearchCache $cache): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => ['An Idempotency-Key header of 1 to 255 characters is required.']]);
        }
        $allowed = ['url', 'final_url', 'fetched_at', 'http_status', 'content_type', 'content_sha256', 'byte_length', 'truncated', 'from_cache'];
        $extra = array_diff(array_keys($request->all()), $allowed);
        if ($extra !== []) {
            throw ValidationException::withMessages(['body' => ['Unknown keys: '.implode(', ', $extra).'.']]);
        }
        $data = $request->validate([
            'url' => ['required', 'string', 'max:2048', 'url:http,https'],
            'final_url' => ['required', 'string', 'max:2048', 'url:http,https'],
            'fetched_at' => ['required', 'string', 'max:40'],
            'http_status' => ['required', 'integer', 'min:100', 'max:599'],
            'content_type' => ['present', 'nullable', 'string', 'max:255'],
            'content_sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'byte_length' => ['required', 'integer', 'min:0', 'max:10000000'],
            'truncated' => ['required', 'boolean:strict'],
            'from_cache' => ['sometimes', 'boolean:strict'],
        ]);
        $fromCache = ($data['from_cache'] ?? false) === true;
        $fetchedAt = $fromCache ? self::cachedTimestamp($cache, $data) : self::timestamp((string) $data['fetched_at']);

        try {
            $result = $record->handle(AuthenticateCapabilityToken::claims($request), new FetchRecord(
                url: (string) $data['url'],
                finalUrl: (string) $data['final_url'],
                fetchedAt: $fetchedAt,
                httpStatus: (int) $data['http_status'],
                contentType: isset($data['content_type']) && is_string($data['content_type']) ? $data['content_type'] : null,
                contentSha256: (string) $data['content_sha256'],
                byteLength: (int) $data['byte_length'],
                truncated: (bool) $data['truncated'],
            ), $key);
        } catch (FetchRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different request.', 409);
        }

        return ApiResponse::ok($result['data'], $result['status']);
    }

    /**
     * A record that reuses the shared research cache keeps the page's original fetch time (rule 6), so
     * the 15 minute window does not apply; instead a live cache entry for the same URL must carry
     * exactly this final URL, time and content hash, or nothing is recorded.
     *
     * @param  array<string, mixed>  $data
     */
    private static function cachedTimestamp(SharedResearchCache $cache, array $data): CarbonImmutable
    {
        $fail = fn (): ValidationException => ValidationException::withMessages(['from_cache' => ['No live shared cache entry matches this record; fetch the page instead.']]);
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', (string) $data['fetched_at']) !== 1) {
            throw $fail();
        }
        try {
            $at = CarbonImmutable::parse((string) $data['fetched_at']);
        } catch (Throwable) {
            throw $fail();
        }
        $entry = $cache->lookup((string) $data['url']);
        if ($entry === null || $entry['final_url'] !== $data['final_url'] || $entry['content_hash'] !== $data['content_sha256']
            || ! CarbonImmutable::parse($entry['fetched_at'])->equalTo($at)) {
            throw $fail();
        }

        return $at;
    }

    /** RFC 3339, at most 15 minutes old and 5 minutes ahead of Laravel's clock. */
    private static function timestamp(string $value): CarbonImmutable
    {
        $fail = fn (): ValidationException => ValidationException::withMessages(['fetched_at' => ['fetched_at must be an RFC 3339 time within the last 15 minutes.']]);
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            throw $fail();
        }
        try {
            $at = CarbonImmutable::parse($value);
        } catch (Throwable) {
            throw $fail();
        }
        $now = CarbonImmutable::now();
        if ($at->lessThan($now->subMinutes(15)) || $at->greaterThan($now->addMinutes(5))) {
            throw $fail();
        }

        return $at;
    }
}
