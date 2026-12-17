<?php

declare(strict_types=1);

namespace App\Modules\Shared\Http;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Knowledge\Domain\InvalidOccasion;
use App\Modules\Shared\Application\IdempotentRequests;
use App\Modules\Shared\Domain\RequestRefused;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Shared plumbing of the Phase 7 owner controllers: idempotent write, error mapping, locale, strict bodies. */
final readonly class IntelWrites
{
    public function __construct(private IdempotentRequests $requests) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  Closure(): array<string, mixed>  $work
     */
    public function write(Request $request, ?string $client, string $operation, array $input, Closure $work, int $createdStatus = 201): JsonResponse
    {
        try {
            $result = $this->requests->run($client, (string) $request->user()?->getAuthIdentifier(), $operation, (string) $request->header('Idempotency-Key'), $input, $work);
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        } catch (InvalidOccasion $e) {
            return ApiResponse::error('invalid_occasion', $e->getMessage(), 422);
        } catch (RequestRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? $createdStatus : 200);
    }

    public static function locale(Request $request): string
    {
        $asked = $request->query('locale');
        $locale = is_string($asked) ? $asked : (string) $request->user()?->locale;

        return in_array($locale, ['en', 'ckb', 'ar'], true) ? $locale : 'en';
    }

    /** @param list<string> $fields */
    public static function known(Request $request, array $fields): void
    {
        if (array_diff(array_keys($request->all()), $fields) !== []) {
            throw ValidationException::withMessages(['input' => 'Unsupported fields.']);
        }
    }
}
