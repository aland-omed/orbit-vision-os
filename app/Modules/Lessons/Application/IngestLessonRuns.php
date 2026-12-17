<?php

declare(strict_types=1);

namespace App\Modules\Lessons\Application;

use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Domain\ScheduledJob;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Scheduled `lessons.ingest` (every 15 minutes, no model spend): turns completed W13 `lessons` runs
 * into candidates. The model's evidence refs are checked against the client's own rows; refs that do
 * not exist are dropped and a candidate left without evidence is dropped. Model confidence is capped
 * (0.8, and 0.5 with a single ref), because agreement of separate evidence is what earns confidence.
 * Idempotent: the dedupe key is the run and the title.
 */
final readonly class IngestLessonRuns implements ScheduledJob
{
    public function __construct(private DatabaseScope $scope) {}

    public function handle(CarbonImmutable $occurrence): void
    {
        $this->ingest($occurrence);
    }

    /** @return array{created: int, dropped: int} */
    public function ingest(CarbonImmutable $now): array
    {
        return $this->scope->runAsOwner(function () use ($now): array {
            $out = ['created' => 0, 'dropped' => 0];
            $runs = WorkflowRun::query()->where('definition_key', 'lessons')->where('status', 'completed')
                ->where('created_at', '>=', $now->subDays(14)->utc()->format('Y-m-d H:i:s.u\Z'))->get();
            foreach ($runs as $run) {
                $step = RunStep::query()->where('run_id', $run->id)->where('key', 'candidates')->where('status', StepStatus::Completed->value)->orderByDesc('attempt')->first();
                $candidates = $step?->output['output']['candidates'] ?? null;
                if ($run->client_id === null || ! is_array($candidates)) {
                    continue;
                }
                foreach ($candidates as $c) {
                    $evidence = is_array($c) ? $this->verified($run->client_id, (array) ($c['evidence'] ?? [])) : [];
                    if (! is_array($c) || $evidence === [] || ! is_string($c['title'] ?? null) || ! is_string($c['body'] ?? null) || ! in_array($c['kind'] ?? null, ['do', 'avoid', 'observation'], true)) {
                        $out['dropped']++;

                        continue;
                    }
                    $cap = count($evidence) === 1 ? 0.5 : 0.8;
                    $confidence = round(max(0.0, min($cap, (float) ($c['confidence'] ?? 0))), 2);
                    $at = now()->utc()->format('Y-m-d H:i:s.u\Z');
                    $out['created'] += DB::table('lesson_candidates')->insertOrIgnore([
                        'id' => (string) Str::uuid7(), 'client_id' => $run->client_id, 'title' => mb_substr($c['title'], 0, 200), 'body' => mb_substr($c['body'], 0, 2000), 'kind' => $c['kind'],
                        'origin' => 'model', 'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'confidence' => $confidence, 'status' => 'candidate',
                        'dedupe_key' => hash('sha256', "model|{$run->id}|".mb_strtolower(trim($c['title']))), 'run_id' => $run->id, 'created_at' => $at, 'updated_at' => $at,
                    ]);
                }
            }

            return $out;
        });
    }

    /**
     * @param  array<mixed>  $refs
     * @return list<array{type: string, ref: string}>
     */
    private function verified(string $clientId, array $refs): array
    {
        $ok = [];
        foreach ($refs as $r) {
            if (! is_array($r) || ! is_string($r['ref'] ?? null) || ! Str::isUuid($r['ref'])) {
                continue;
            }
            $table = match ($r['type'] ?? null) {
                'approval' => 'approvals',
                'step' => 'run_steps',
                default => null,
            };
            if ($table !== null && DB::table($table)->where('id', strtolower($r['ref']))->where('client_id', $clientId)->exists()) {
                $ok[] = ['type' => $r['type'], 'ref' => strtolower($r['ref'])];
            }
        }

        return $ok;
    }
}
