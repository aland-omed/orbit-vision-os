<?php

declare(strict_types=1);

namespace App\Modules\Lessons\Application;

use App\Modules\Lessons\Infrastructure\LessonCandidate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds candidate lessons from persisted rejection reasons (W13, in code, no model spend). A reason
 * becomes a candidate only when at least MIN_EVIDENCE decided approvals of the client carry it, and
 * every one of them is linked as evidence. Confidence is the reason's share of decided approvals,
 * scaled down while evidence is thin. A candidate the owner already decided is never proposed again;
 * one still open is refreshed with the newer evidence.
 */
final class GenerateLessonCandidates
{
    public const MIN_EVIDENCE = 3;

    public const MAX_EVIDENCE_LINKS = 20;

    /**
     * @return array{created: int, refreshed: int, metrics: array{state: string, reason: string}}
     */
    public function handle(string $clientId, string $locale = 'en'): array
    {
        $decided = (int) DB::table('approvals')->where('client_id', $clientId)->whereIn('status', LessonPatterns::DECIDED)->count();
        $out = ['created' => 0, 'refreshed' => 0, 'metrics' => ['state' => 'not_available', 'reason' => (string) __('intel.lessons.metrics_not_available', [], $locale)]];
        if ($decided === 0) {
            return $out;
        }
        $byReason = DB::table('approvals')->where('client_id', $clientId)->whereIn('status', ['rejected', 'revise_requested'])->whereNotNull('reason_code')
            ->orderBy('decided_at')->orderBy('id')->get(['id', 'reason_code', 'status'])->groupBy('reason_code');

        foreach ($byReason as $reason => $rows) {
            $count = $rows->count();
            if ($count < self::MIN_EVIDENCE) {
                continue;
            }
            $reasonLabel = (string) __('intel.reasons.'.$reason, [], $locale);
            $evidence = $rows->take(self::MAX_EVIDENCE_LINKS)->map(fn ($r): array => ['type' => 'approval', 'ref' => $r->id, 'note' => $r->status])->values()->all();
            $confidence = round(min(0.95, ($count / $decided) * min(1.0, $count / 5)), 2);
            $key = hash('sha256', "rej|{$clientId}|{$reason}");
            $fields = [
                'title' => mb_substr((string) __('intel.lessons.rejection_title', ['reason' => $reasonLabel], $locale), 0, 200),
                'body' => (string) __('intel.lessons.rejection_body', ['count' => $count, 'total' => $decided, 'reason' => $reasonLabel], $locale),
                'evidence' => $evidence, 'confidence' => $confidence,
            ];

            $existing = LessonCandidate::query()->where('client_id', $clientId)->where('dedupe_key', $key)->lockForUpdate()->first();
            if ($existing === null) {
                $now = now()->utc()->format('Y-m-d H:i:s.u\Z');
                $out['created'] += DB::table('lesson_candidates')->insertOrIgnore(['id' => (string) Str::uuid7(), 'client_id' => $clientId, 'kind' => 'avoid', 'origin' => 'rejections',
                    'status' => 'candidate', 'dedupe_key' => $key, 'created_at' => $now, 'updated_at' => $now] + array_merge($fields, ['evidence' => json_encode($evidence, JSON_THROW_ON_ERROR)]));
            } elseif ($existing->status === 'candidate') {
                $existing->fill($fields)->save();
                $out['refreshed']++;
            }
        }

        return $out;
    }
}
