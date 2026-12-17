<?php

declare(strict_types=1);

namespace App\Modules\Reports\Http;

use App\Modules\Reports\Application\BuildMonthlyReport;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ClientWrites;
use App\Modules\Workflows\Http\RunningRoleStep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `report_read` (scope `ads:read`, the Ads analyst's running step): the deterministic snapshot of a
 * month, built by code from stored publications, metrics, baselines and ad snapshots (W12 "metrics
 * snapshot by code"). An approved or pending report is returned unchanged; a draft is rebuilt from the
 * same stored rows. It reads and derives; it submits and approves nothing.
 */
final readonly class InternalReportController
{
    public function __construct(private RunningRoleStep $guard, private BuildMonthlyReport $build) {}

    public function show(Request $request, string $month): JsonResponse
    {
        $resolved = $this->guard->resolve($request, 'ads_analyst', false);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        try {
            $report = $this->build->handle($resolved['client'], $month);
        } catch (Refusal $e) {
            return ClientWrites::refusal($e);
        }

        return ApiResponse::ok(['report' => [
            'id' => $report->id, 'month' => $report->month(), 'status' => $report->status, 'snapshot' => $report->snapshot,
            'deterministic_narrative' => $report->narrative, 'confidence_notes' => $report->confidence_notes, 'data_sources' => $report->data_sources,
            'note' => 'Figures come from stored rows. recorded_fixture sources are sample data, not real performance; test-mode publications were not posted.',
        ]]);
    }
}
