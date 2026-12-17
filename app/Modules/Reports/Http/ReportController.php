<?php

declare(strict_types=1);

namespace App\Modules\Reports\Http;

use App\Modules\Reports\Application\BuildMonthlyReport;
use App\Modules\Reports\Application\ReportWorkflow;
use App\Modules\Reports\Infrastructure\Report;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ClientWrites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Owner-only monthly reports (docs/API-CONTRACTS.md, "Phase 6"). */
final readonly class ReportController
{
    public function __construct(private ClientWrites $http, private BuildMonthlyReport $build, private ReportWorkflow $workflow) {}

    public function index(string $client): JsonResponse
    {
        $this->http->authorize($client);

        return ApiResponse::ok(['reports' => Report::query()->where('client_id', strtolower($client))->orderByDesc('period_start')->limit(36)->get()->map(fn (Report $r): array => $this->present($r, false))->all()]);
    }

    public function show(string $client, string $report): JsonResponse
    {
        $this->http->authorize($client);
        $row = Report::query()->where('client_id', strtolower($client))->find(strtolower($report));

        return $row instanceof Report ? ApiResponse::ok(['report' => $this->present($row, true)]) : ApiResponse::error('not_found', 'Not found.', 404);
    }

    public function store(Request $request, string $client): JsonResponse
    {
        $this->http->authorize($client, true);
        $data = $request->validate(['month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $client = strtolower($client);

        return $this->http->write($request, $client, 'report:build', $data, fn (): array => ['report' => $this->present($this->build->handle($client, $data['month']), true)]);
    }

    public function submit(Request $request, string $client, string $report): JsonResponse
    {
        $this->http->authorize($client, true);
        $client = strtolower($client);

        return $this->http->write($request, $client, 'report:submit:'.strtolower($report), [], fn (): array => ['report' => $this->present($this->workflow->submit($client, strtolower($report), (string) $request->user()?->getAuthIdentifier()), false)], 200);
    }

    public function pack(Request $request, string $client, string $report): JsonResponse
    {
        $this->http->authorize($client, true, ['approve-publish-ads']);
        $client = strtolower($client);

        return $this->http->write($request, $client, 'report:pack:'.strtolower($report), [], fn (): array => ['report' => $this->present($this->workflow->exportPack($client, strtolower($report)), false)], 200);
    }

    /** @return array<string, mixed> */
    private function present(Report $r, bool $full): array
    {
        $base = ['id' => $r->id, 'month' => $r->month(), 'status' => $r->status, 'approval_id' => $r->approval_id, 'pack_path' => $r->pack_path, 'pack_hash' => $r->pack_hash, 'generated_at' => $r->generated_at->toIso8601String()];

        return $full ? $base + ['snapshot' => $r->snapshot, 'narrative' => $r->narrative, 'confidence_notes' => $r->confidence_notes, 'data_sources' => $r->data_sources] : $base;
    }
}
