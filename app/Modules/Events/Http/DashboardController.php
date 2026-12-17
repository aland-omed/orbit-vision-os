<?php

declare(strict_types=1);

namespace App\Modules\Events\Http;

use App\Modules\Events\Application\GetDashboardCounters;
use App\Modules\Events\Application\SetAiPaused;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class DashboardController
{
    public function counters(GetDashboardCounters $query): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);

        return ApiResponse::ok($query->handle());
    }

    public function pause(Request $request, SetAiPaused $action): JsonResponse
    {
        return $this->set($request, $action, true);
    }

    public function resume(Request $request, SetAiPaused $action): JsonResponse
    {
        return $this->set($request, $action, false);
    }

    private function set(Request $request, SetAiPaused $action, bool $paused): JsonResponse
    {
        Gate::authorize(Permission::ControlAi->value);
        $user = $request->user();
        assert($user instanceof User);

        return ApiResponse::ok(['ai_paused' => $action->handle($paused, $user)]);
    }
}
