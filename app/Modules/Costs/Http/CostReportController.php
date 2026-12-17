<?php

declare(strict_types=1);

namespace App\Modules\Costs\Http;

use App\Modules\Costs\Application\CostReports;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Shared\Http\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Per-role cost dashboard and reconciliation rows (docs/API-CONTRACTS.md "Cost optimization"). */
final readonly class CostReportController
{
    public function __construct(private CostReports $reports) {}

    public function byRole(Request $request): JsonResponse
    {
        Gate::authorize(Permission::ViewCosts->value);
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after:from']]);

        return ApiResponse::ok(['roles' => $this->reports->byRole(
            isset($data['from']) ? CarbonImmutable::parse($data['from']) : null,
            isset($data['to']) ? CarbonImmutable::parse($data['to']) : null,
        ), 'note' => 'All amounts are estimates from the cost ledger until reconciled.']);
    }

    public function reconciliations(): JsonResponse
    {
        Gate::authorize(Permission::ViewCosts->value);
        $rows = DB::table('cost_reconciliations')->orderByDesc('period_start')->orderBy('provider')->limit(104)->get();

        return ApiResponse::ok(['reconciliations' => $rows->map(fn (object $r): array => [
            'provider' => $r->provider, 'period_start' => $r->period_start, 'period_end' => $r->period_end, 'usd_estimate' => (string) $r->usd_estimate,
            'usd_reported' => $r->usd_reported === null ? null : (string) $r->usd_reported, 'drift_usd' => $r->drift_usd === null ? null : (string) $r->drift_usd,
            'drift_ratio' => $r->drift_ratio === null ? null : (string) $r->drift_ratio, 'status' => $r->status, 'detail' => json_decode((string) $r->detail, true),
        ])->all()]);
    }
}
