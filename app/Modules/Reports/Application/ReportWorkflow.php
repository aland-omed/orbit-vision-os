<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Approvals\Domain\ExternalApprovalEffect;
use App\Modules\Approvals\Infrastructure\ExternalApproval;
use App\Modules\Reports\Infrastructure\Report;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Submitting a report opens its approval row; an approval decision moves the report; only an
 * approved report can be exported as a client pack (HTML plus JSON, hashed).
 */
final readonly class ReportWorkflow implements ExternalApprovalEffect
{
    public function __construct(private DatabaseScope $scope) {}

    public function subjectType(): string
    {
        return 'report';
    }

    public function decided(ExternalApproval $approval, bool $approved): void
    {
        Report::query()->where('client_id', $approval->client_id)->whereKey($approval->subject_id)->where('status', 'pending_approval')
            ->update(['status' => $approved ? 'approved' : 'rejected', 'updated_at' => now()]);
    }

    /** @throws Refusal */
    public function submit(string $clientId, string $reportId, string $userId): Report
    {
        return $this->scope->runAsOwner(fn (): Report => DB::transaction(function () use ($clientId, $reportId, $userId): Report {
            $report = Report::query()->where('client_id', $clientId)->lockForUpdate()->find($reportId);
            if (! $report instanceof Report) {
                throw new Refusal('not_found', 'Not found.', 404);
            }
            if ($report->status !== 'draft') {
                return $report;
            }
            $approvalId = (string) Str::uuid7();
            ExternalApproval::query()->create(['id' => $approvalId, 'client_id' => $clientId, 'kind' => 'report', 'subject_type' => 'report', 'subject_id' => $report->id, 'status' => 'pending', 'requested_by' => $userId]);
            $report->update(['status' => 'pending_approval', 'approval_id' => $approvalId]);

            return $report;
        }));
    }

    /** @throws Refusal */
    public function exportPack(string $clientId, string $reportId): Report
    {
        return $this->scope->runAsOwner(fn (): Report => DB::transaction(function () use ($clientId, $reportId): Report {
            $report = Report::query()->where('client_id', $clientId)->lockForUpdate()->find($reportId);
            if (! $report instanceof Report) {
                throw new Refusal('not_found', 'Not found.', 404);
            }
            $approval = $report->approval_id === null ? null : ExternalApproval::query()->find($report->approval_id);
            if ($report->status !== 'approved' || ! $approval instanceof ExternalApproval || ! $approval->isApproved()) {
                throw new Refusal('report_not_approved', 'Only an approved report can be exported as a client pack.', 422);
            }
            $dir = "orbit/reports/{$clientId}/{$report->month()}";
            $json = json_encode(['month' => $report->month(), 'snapshot' => $report->snapshot, 'narrative' => $report->narrative, 'confidence_notes' => $report->confidence_notes, 'data_sources' => $report->data_sources], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $html = $this->html($report);
            Storage::disk('local')->put("{$dir}/report.json", $json);
            Storage::disk('local')->put("{$dir}/report.html", $html);
            $report->update(['pack_path' => $dir, 'pack_hash' => hash('sha256', $json.$html)]);

            return $report;
        }));
    }

    private function html(Report $r): string
    {
        $sections = '';
        foreach ($r->narrative['sections'] as $s) {
            $sections .= '<section><h2>'.e(Str::headline($s['key'])).' <small>(confidence: '.e($s['confidence']).')</small></h2><p>'.e($s['text']).'</p></section>';
        }
        $notes = implode('', array_map(fn (string $n): string => '<li>'.e($n).'</li>', $r->confidence_notes));

        return '<!doctype html><html lang="en"><meta charset="utf-8"><title>Report '.e($r->month()).'</title><body><h1>Monthly report '.e($r->month()).'</h1>'.$sections.'<h2>Confidence notes</h2><ul>'.$notes.'</ul></body></html>';
    }
}
