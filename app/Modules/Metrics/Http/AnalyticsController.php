<?php

declare(strict_types=1);

namespace App\Modules\Metrics\Http;

use App\Modules\Metrics\Application\AnalyticsView;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ClientWrites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Owner-only analytics read (docs/API-CONTRACTS.md, "Phase 6"). */
final readonly class AnalyticsController
{
    public function __construct(private ClientWrites $http, private AnalyticsView $view) {}

    public function show(Request $request, string $client): JsonResponse
    {
        $this->http->authorize($client);
        $q = $request->validate(['platform' => ['sometimes', 'string', 'in:instagram,facebook_page'], 'format' => ['sometimes', 'string', 'max:16'], 'metric' => ['sometimes', 'string', 'max:40']]);

        return ApiResponse::ok($this->view->handle(strtolower($client), $q['platform'] ?? null, $q['format'] ?? null, $q['metric'] ?? null));
    }
}
