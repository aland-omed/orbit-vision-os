<?php

declare(strict_types=1);

namespace App\Modules\Events\Http;

use App\Modules\Events\Application\GetOfficeEvents;
use App\Modules\Events\Application\GetOfficeSnapshot;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Shared\Http\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class OfficeController
{
    public function snapshot(GetOfficeSnapshot $query): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);

        return ApiResponse::ok($query->handle());
    }

    public function events(Request $request, GetOfficeEvents $query): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $input = $request->validate([
            'after' => ['nullable', 'integer', 'min:0'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.GetOfficeEvents::MAX_LIMIT],
        ]);

        return ApiResponse::ok($query->handle(
            after: (int) ($input['after'] ?? 0),
            from: isset($input['from']) ? CarbonImmutable::parse($input['from']) : null,
            to: isset($input['to']) ? CarbonImmutable::parse($input['to']) : null,
            limit: (int) ($input['limit'] ?? 200),
        ));
    }
}
