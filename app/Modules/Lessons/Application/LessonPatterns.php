<?php

declare(strict_types=1);

namespace App\Modules\Lessons\Application;

use Illuminate\Support\Facades\DB;

/** Feedback patterns of one client from persisted approval decisions (the Feedback and Learning page). */
final class LessonPatterns
{
    /** Decided approvals only: a pending approval says nothing about the owner's taste yet. */
    public const DECIDED = ['approved', 'rejected', 'revise_requested'];

    /** @return array{approvals: array<string, int>, rejection_reasons: list<array{reason_code: string, count: int, share: float}>, by_kind: list<array{kind: string, approved: int, rejected: int}>} */
    public function for(string $clientId): array
    {
        $rows = DB::table('approvals')->where('client_id', $clientId)->whereIn('status', self::DECIDED)
            ->selectRaw('status, kind, reason_code, count(*) as n')->groupBy('status', 'kind', 'reason_code')->get();

        $totals = ['total' => 0, 'approved' => 0, 'rejected' => 0, 'revise_requested' => 0];
        $reasons = [];
        $kinds = [];
        foreach ($rows as $r) {
            $n = (int) $r->n;
            $totals['total'] += $n;
            $totals[$r->status] += $n;
            $kinds[$r->kind] ??= ['kind' => $r->kind, 'approved' => 0, 'rejected' => 0];
            if ($r->status === 'approved') {
                $kinds[$r->kind]['approved'] += $n;
            } else {
                $kinds[$r->kind]['rejected'] += $n;
            }
            if ($r->status !== 'approved' && $r->reason_code !== null) {
                $reasons[$r->reason_code] = ($reasons[$r->reason_code] ?? 0) + $n;
            }
        }
        arsort($reasons);
        $negative = $totals['rejected'] + $totals['revise_requested'];
        $list = [];
        foreach ($reasons as $code => $count) {
            $list[] = ['reason_code' => (string) $code, 'count' => $count, 'share' => $negative === 0 ? 0.0 : round($count / $negative, 2)];
        }
        ksort($kinds);

        return ['approvals' => $totals, 'rejection_reasons' => $list, 'by_kind' => array_values($kinds)];
    }
}
