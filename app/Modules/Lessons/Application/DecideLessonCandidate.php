<?php

declare(strict_types=1);

namespace App\Modules\Lessons\Application;

use App\Modules\Knowledge\Infrastructure\Lesson;
use App\Modules\Lessons\Infrastructure\LessonCandidate;
use App\Modules\Shared\Domain\RequestRefused;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The owner's decision on a candidate (W13). Accepting writes an approved lesson with the owner's
 * stamp and links it back; rejecting records why. A decided candidate never changes again.
 */
final class DecideLessonCandidate
{
    /**
     * @param  array{title?: string, body?: string, kind?: string}  $edits
     * @return array{candidate: LessonCandidate, lesson_id: string}
     */
    public function accept(string $clientId, string $id, string $userId, array $edits, CarbonImmutable $now): array
    {
        $candidate = $this->open($clientId, $id);
        $at = $now->utc()->format('Y-m-d H:i:s.u\Z');
        $lesson = Lesson::query()->create([
            'id' => (string) Str::uuid7(), 'client_id' => $clientId, 'title' => $edits['title'] ?? $candidate->title, 'body' => $edits['body'] ?? $candidate->body,
            'kind' => $edits['kind'] ?? $candidate->kind, 'source_ref' => 'candidate:'.$candidate->id, 'status' => 'approved', 'created_by' => $userId,
            'approved_by' => $userId, 'approved_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $candidate->fill(['status' => 'accepted', 'decided_by' => $userId, 'decided_at' => $at, 'lesson_id' => $lesson->id])->save();

        return ['candidate' => $candidate, 'lesson_id' => $lesson->id];
    }

    public function reject(string $clientId, string $id, string $userId, string $note, CarbonImmutable $now): LessonCandidate
    {
        $candidate = $this->open($clientId, $id);
        $candidate->fill(['status' => 'rejected', 'decided_by' => $userId, 'decided_at' => $now->utc()->format('Y-m-d H:i:s.u\Z'), 'decision_note' => $note])->save();

        return $candidate;
    }

    private function open(string $clientId, string $id): LessonCandidate
    {
        $candidate = LessonCandidate::query()->where('client_id', $clientId)->lockForUpdate()->findOrFail($id);
        if ($candidate->status !== 'candidate') {
            throw new RequestRefused('already_decided', 'This candidate was already decided.');
        }

        return $candidate;
    }
}
