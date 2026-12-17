<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Knowledge\Infrastructure\ClientMemoryRequest;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class MemoryWrites
{
    public function __construct(private DatabaseScope $scope) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  Closure(): array<string, mixed>  $work
     * @return array{data: array<string, mixed>, created: bool}
     */
    public function run(?string $client, string $actor, string $operation, string $key, array $input, Closure $work): array
    {
        if (preg_match('/^[A-Za-z0-9:._-]{8,255}$/', $key) !== 1) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'Provide a stable key of 8–255 safe characters.']);
        }
        $identity = hash('sha256', $actor.':'.$client.':'.$operation.':'.$key);
        $hash = hash('sha256', json_encode(self::canonical($input), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        return $this->scope->runAsOwner(fn (): array => DB::transaction(function () use ($client, $identity, $hash, $work): array {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['memory-request:'.$identity]);
            $existing = ClientMemoryRequest::query()->where('key_hash', $identity)->first();
            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_hash, $hash)) {
                    throw new IdempotencyConflict('This key already identifies different content.');
                }
                $response = $existing->getAttribute('response');
                if (! is_array($response)) {
                    throw new RuntimeException('Stored response is invalid.');
                }

                return ['data' => $response, 'created' => false];
            }
            $data = $work();
            ClientMemoryRequest::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $client ?? $data['id'],
                'key_hash' => $identity, 'request_hash' => $hash, 'response' => $data, 'created_at' => now()]);

            return ['data' => $data, 'created' => true];
        }));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
