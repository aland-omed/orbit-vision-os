<?php

declare(strict_types=1);

namespace App\Modules\Shared\Http;

use Illuminate\Http\JsonResponse;

/**
 * The `{ok, data, error:{code, message}}` envelope from docs/API-CONTRACTS.md.
 */
final class ApiResponse
{
    public static function ok(mixed $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['ok' => true, 'data' => $data, 'error' => null], $status);
    }

    /** @param array<string, mixed> $details extra fields of the error object (for example the budget scope) */
    public static function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'data' => null, 'error' => ['code' => $code, 'message' => $message] + ($details === [] ? [] : ['details' => $details])], $status);
    }
}
