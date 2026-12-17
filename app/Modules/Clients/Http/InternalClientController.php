<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * `graph_read_clients` for agent tools. The capability middleware has already set the database
 * scope from the token, so a client token can only ever see its own client row.
 */
final class InternalClientController
{
    public function index(): JsonResponse
    {
        return ApiResponse::ok(Client::query()->orderBy('name')->get()->map(ClientPresenter::present(...))->all());
    }

    public function show(string $client): JsonResponse
    {
        $model = Client::query()->find($client);

        return $model === null
            ? ApiResponse::error('not_found', 'Client not found.', 404)
            : ApiResponse::ok(ClientPresenter::present($model));
    }
}
