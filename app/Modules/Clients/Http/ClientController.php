<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Shared\Http\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * `/api/v1/clients` for signed-in users. Rows are already limited by the user's database scope;
 * the policy decides whether the role may look at clients at all.
 */
final class ClientController
{
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Client::class);

        return ApiResponse::ok(Client::query()->orderBy('name')->get()->map(ClientPresenter::present(...))->all());
    }

    public function store(Request $request, MemoryWrites $writes): JsonResponse
    {
        Gate::authorize('create', Client::class);
        $data = $this->profile($request);
        $data['slug'] = $data['slug'] ?? Str::slug((string) $data['name']).'-'.Str::lower(Str::random(6));
        try {
            $result = $writes->run(null, (string) $request->user()?->getAuthIdentifier(), 'client:create', (string) $request->header('Idempotency-Key'), $request->only(array_keys($data)), function () use ($data): array {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['client-slug:'.$data['slug']]);
                if (Client::query()->where('slug', $data['slug'])->exists()) {
                    throw ValidationException::withMessages(['slug' => 'This slug is already in use.']);
                }
                $model = Client::query()->create($data);

                return ClientPresenter::present($model->refresh());
            });
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? 201 : 200);
    }

    public function update(Request $request, string $client, MemoryWrites $writes): JsonResponse
    {
        $model = Client::query()->findOrFail($client);
        Gate::authorize('create', Client::class);
        Gate::authorize('view', $model);
        $request->validate(['expected_updated_at' => ['required', 'date']]);
        $data = $this->profile($request, true, $client);
        $input = $data + ['expected_updated_at' => $request->input('expected_updated_at')];
        try {
            $result = $writes->run($client, (string) $request->user()?->getAuthIdentifier(), 'client:update', (string) $request->header('Idempotency-Key'), $input, function () use ($client, $data, $request): array {
                $locked = Client::query()->lockForUpdate()->findOrFail($client);
                $stamp = $locked->getAttribute('profile_updated_at') ?? $locked->getAttribute('updated_at');
                if (! CarbonImmutable::parse((string) $request->input('expected_updated_at'))->eq($stamp)) {
                    throw new ConflictHttpException('Client profile changed; refresh before saving.');
                }
                $now = CarbonImmutable::now();
                if (isset($data['slug'])) {
                    DB::select('select pg_advisory_xact_lock(hashtext(?))', ['client-slug:'.$data['slug']]);
                }
                if (isset($data['slug']) && Client::query()->where('slug', $data['slug'])->whereKeyNot($client)->exists()) {
                    throw ValidationException::withMessages(['slug' => 'This slug is already in use.']);
                }
                $locked->fill($data)->forceFill(['profile_updated_at' => $now->greaterThan($stamp) ? $now : CarbonImmutable::instance($stamp)->addMicrosecond()])->save();

                return ClientPresenter::present($locked->refresh());
            });
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        }

        return ApiResponse::ok($result['data']);
    }

    /** @return array<string, mixed> */
    private function profile(Request $request, bool $patch = false, ?string $id = null): array
    {
        $allowed = ['name', 'slug', 'sector', 'city', 'languages', 'timezone', ...($patch ? ['expected_updated_at', 'status'] : [])];
        if (array_diff(array_keys($request->all()), $allowed) !== []) {
            throw ValidationException::withMessages(['input' => 'Unknown profile fields; budgets and contracts cannot be edited here.']);
        }
        $required = $patch ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'min:1', 'max:200'],
            'slug' => ['sometimes', 'string', 'max:200', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'sector' => ['nullable', 'string', 'max:200'], 'city' => ['nullable', 'string', 'max:200'],
            'languages' => [$required, 'array', 'min:1', 'max:3'], 'languages.*' => ['distinct', Rule::in(['en', 'ckb', 'ar'])],
            'timezone' => ['sometimes', 'timezone'], 'status' => ['sometimes', Rule::in(['active', 'archived'])],
        ]);
    }

    public function show(string $client): JsonResponse
    {
        $model = Client::query()->find($client);
        if ($model === null) {
            return ApiResponse::error('not_found', 'Client not found.', 404);
        }
        Gate::authorize('view', $model);

        return ApiResponse::ok(ClientPresenter::present($model));
    }
}
