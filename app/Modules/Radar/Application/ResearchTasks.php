<?php

declare(strict_types=1);

namespace App\Modules\Radar\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Policy\Domain\WebDomainPolicy;
use App\Modules\Radar\Domain\IsoWeek;
use App\Modules\Radar\Domain\OpportunityScore;
use App\Modules\Radar\Infrastructure\Opportunity;
use App\Modules\Radar\Infrastructure\ResearchTask;
use App\Modules\Shared\Domain\RequestRefused;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * Human research tasks (p7.radar): create, structured 15-minute capture, screenshot evidence, close.
 * Closing turns each finding into a `human_capture` opportunity for every active client of the
 * sector, with the capture time as the evidence time. Callers run under the owner scope.
 */
final class ResearchTasks
{
    public const MAX_FINDINGS = 10;

    /** @param array<string, mixed> $data */
    public function create(string $userId, array $data): ResearchTask
    {
        $due = CarbonImmutable::parse((string) $data['due_at']);

        return ResearchTask::query()->create([
            'sector' => mb_strtolower(trim((string) $data['sector'])), 'title' => trim((string) $data['title']), 'instructions' => trim((string) $data['instructions']),
            'assignee_user_id' => $data['assignee_user_id'] ?? null, 'created_by' => $userId, 'due_at' => $due, 'iso_week' => IsoWeek::of($due), 'status' => 'open',
        ]);
    }

    /** @param array<string, mixed> $data */
    public function capture(string $id, array $data, CarbonImmutable $now): ResearchTask
    {
        $task = ResearchTask::query()->lockForUpdate()->findOrFail($id);
        if ($task->status !== 'open') {
            throw new RequestRefused('already_captured', 'This task already has a capture.');
        }
        $findings = [];
        foreach ((array) $data['findings'] as $i => $f) {
            $screenshot = $f['screenshot_key'] ?? null;
            if ($screenshot !== null && (! is_string($screenshot) || ! preg_match('#^radar/'.preg_quote($task->id, '#').'/[0-9a-f]{64}\.png$#', $screenshot) || ! Storage::disk('local')->exists($screenshot))) {
                throw new RequestRefused('unknown_evidence', "Finding {$i} names a screenshot that was not uploaded for this task.", 422);
            }
            $findings[] = ['headline' => trim((string) $f['headline']), 'detail' => trim((string) ($f['detail'] ?? '')), 'source_url' => (string) $f['source_url'],
                'observed_on' => (string) $f['observed_on'], 'screenshot_key' => $screenshot];
        }
        $task->fill(['status' => 'captured', 'captured_at' => $now, 'capture' => ['findings' => $findings, 'minutes_spent' => (int) $data['minutes_spent']]])->save();

        return $task;
    }

    /** Stores a screenshot for a task; the key is content addressed, so uploading twice stores once. */
    public function evidence(string $id, string $png, string $sha256): string
    {
        $task = ResearchTask::query()->findOrFail($id);
        if ($task->status !== 'open') {
            throw new RequestRefused('task_not_open', 'Screenshots are added while the task is open.');
        }
        $key = "radar/{$task->id}/{$sha256}.png";
        if (! Storage::disk('local')->exists($key) && ! Storage::disk('local')->put($key, $png)) {
            throw new RequestRefused('storage_unavailable', 'Screenshot storage is unavailable.', 503);
        }

        return $key;
    }

    /** @return array{task: ResearchTask, opportunities: int} */
    public function close(string $id, CarbonImmutable $now): array
    {
        $task = ResearchTask::query()->lockForUpdate()->findOrFail($id);
        if ($task->status === 'closed') {
            return ['task' => $task, 'opportunities' => 0];
        }
        if ($task->status !== 'captured' || $task->capture === null || $task->captured_at === null) {
            throw new RequestRefused('not_captured', 'Capture the findings before closing the task.');
        }
        $clients = Client::query()->where('status', 'active')->whereRaw('lower(trim(sector)) = ?', [$task->sector])->orderBy('created_at')->get();
        $created = 0;
        foreach ((array) $task->capture['findings'] as $i => $f) {
            $host = WebDomainPolicy::hostOf($f['source_url']);
            $tier = $host !== null && ($domain = WebDomainPolicy::matchedDomain($host)) !== null ? WebDomainPolicy::trustTier($domain) : 'other';
            $evidence = [['kind' => 'human', 'url' => $f['source_url'], 'title' => $f['headline'], 'fetched_at' => $task->captured_at->utc()->toIso8601ZuluString(),
                'observed_on' => $f['observed_on'], 'trust_tier' => $tier, 'screenshot_key' => $f['screenshot_key'], 'research_task_id' => $task->id]];
            foreach ($clients as $client) {
                $score = OpportunityScore::compute(null, $evidence, null, 'claim', $now);
                if (Opportunity::insertOnce(['client_id' => $client->id, 'kind' => 'human_capture', 'research_task_id' => $task->id,
                    'title' => mb_substr($f['headline'], 0, 300), 'summary' => $f['detail'] !== '' ? $f['detail'] : $f['headline'], 'evidence' => $evidence, 'scores' => $score['scores'],
                    'total_score' => $score['total'], 'iso_week' => IsoWeek::of($now), 'dedupe_key' => hash('sha256', "task|{$task->id}|{$i}|{$client->id}")])) {
                    $created++;
                }
            }
        }
        $task->fill(['status' => 'closed', 'closed_at' => $now])->save();

        return ['task' => $task, 'opportunities' => $created];
    }
}
