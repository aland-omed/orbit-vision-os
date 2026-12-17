<?php

declare(strict_types=1);

namespace App\Modules\Shared\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Shared\Domain\Refusal;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Shared plumbing of the Phase 6 owner controllers: client authorization, idempotent writes
 * (the same key and body returns the stored answer) and the mapping of refusals to API errors.
 */
final readonly class ClientWrites
{
    public function __construct(private MemoryWrites $writes) {}

    /** @param  list<string>  $abilities  extra abilities required (writes add `manage-clients` themselves) */
    public function authorize(string $client, bool $write = false, array $abilities = []): void
    {
        Gate::authorize('view', Client::query()->findOrFail($client));
        Gate::authorize('control-ai');
        if ($write) {
            Gate::authorize('manage-clients');
        }
        foreach ($abilities as $ability) {
            Gate::authorize($ability);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  Closure(): array<string, mixed>  $work
     */
    public function write(Request $request, string $client, string $operation, array $input, Closure $work, int $createdStatus = 201): JsonResponse
    {
        try {
            $result = $this->writes->run(strtolower($client), (string) $request->user()?->getAuthIdentifier(), $operation, (string) $request->header('Idempotency-Key'), $input, $work);
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        } catch (Refusal $e) {
            return self::refusal($e);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? $createdStatus : 200);
    }

    public static function refusal(Refusal $e): JsonResponse
    {
        return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
    }
}
