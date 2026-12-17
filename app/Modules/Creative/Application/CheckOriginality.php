<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Costs\Application\RecordCost;
use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Creative\Domain\ConceptText;
use App\Modules\Creative\Domain\OriginalityRefused;
use App\Modules\Creative\Infrastructure\OriginalityCheck;
use App\Modules\Knowledge\Domain\EmbeddingProvider;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * `originality_check` (docs/API-CONTRACTS.md section B): compares each concept of one `concept` artifact
 * version with the client's APPROVED concept artifacts decided in the last `orbit.originality.window_days`
 * days (default 180), by cosine similarity of embeddings, and records what was measured.
 *
 * It never returns a score it did not compute. Without a ready embedding provider, or with nothing
 * approved in the window to compare against, the check is `not_available` with a reason code. The
 * concept text comes from the stored artifact. A provider failure records nothing and is retried by the
 * caller. Vectors of approved concepts are created on first use (lazily), at an estimated cost recorded
 * against the step. The artifact's own lineage is never an archive entry.
 *
 * Idempotent: key namespaced by the step; same key and artifact return the stored check.
 */
final readonly class CheckOriginality
{
    public function __construct(private EmbeddingProvider $provider, private RecordCost $cost) {}

    /**
     * @return array{status: int, check: OriginalityCheck}
     *
     * @throws OriginalityRefused
     * @throws IdempotencyConflict
     */
    public function handle(CapabilityClaims $claims, string $artifactId, string $idempotencyKey): array
    {
        if ($claims->stepId === null || $claims->runId === null || $claims->clientId === null) {
            throw new OriginalityRefused('forbidden', 403, 'Originality checks are made by role steps only.');
        }
        if ($claims->roleKey !== 'creative_director') {
            throw new OriginalityRefused('forbidden', 403, "Role {$claims->roleKey} may not run originality checks.");
        }
        $artifactId = strtolower($artifactId);
        $key = hash('sha256', "step:{$claims->stepId}:{$idempotencyKey}");
        $requestHash = hash('sha256', "originality:{$artifactId}");

        $existing = OriginalityCheck::query()->where('idempotency_key', $key)->first();
        if ($existing instanceof OriginalityCheck) {
            if (! hash_equals($existing->request_hash, $requestHash)) {
                throw new IdempotencyConflict('This Idempotency-Key was used for a different check.');
            }

            return ['status' => 200, 'check' => $existing];
        }
        $step = RunStep::query()->find($claims->stepId);
        if (! $step instanceof RunStep || $step->stepStatus() !== StepStatus::Running) {
            throw new OriginalityRefused('step_not_running', 409, 'The step is not running.');
        }
        $artifact = Artifact::query()->find($artifactId);
        if (! $artifact instanceof Artifact || $artifact->run_id !== $claims->runId) {
            throw new OriginalityRefused('not_found', 404, 'Concept artifact not found in this run.');
        }
        if ($artifact->kind !== 'concept') {
            throw new OriginalityRefused('invalid_input', 422, 'Only concept artifacts can be checked.');
        }
        $candidates = ConceptText::from($artifact->content);
        if ($candidates === []) {
            throw new OriginalityRefused('invalid_input', 422, 'The artifact holds no concepts with a title, big_idea or hook.');
        }

        $windowDays = (int) config('orbit.originality.window_days', 180);
        $threshold = (string) config('orbit.originality.flag_at', '0.850');
        $base = [
            'client_id' => $artifact->client_id, 'run_id' => $artifact->run_id, 'step_id' => $step->id, 'artifact_id' => $artifact->id,
            'window_days' => $windowDays, 'flag_threshold' => $threshold, 'idempotency_key' => $key, 'request_hash' => $requestHash,
        ];

        $state = $this->provider->status();
        if ($state['state'] !== 'ready') {
            return ['status' => 201, 'check' => $this->store($base + [
                'status' => 'not_available', 'reason_code' => 'embeddings_not_configured',
                'reason' => mb_substr('Embeddings are not configured: '.($state['reason'] ?? 'no provider').' No similarity was computed.', 0, 300),
                'compared_against' => 0, 'results' => [],
            ])];
        }

        $since = CarbonImmutable::now()->subDays($windowDays);
        $archive = Artifact::query()->where('kind', 'concept')->where('status', 'approved')->where('decided_at', '>=', $since)
            ->where('lineage_id', '!=', $artifact->lineage_id)->orderBy('decided_at')->orderBy('id')->limit(200)->get();
        /** @var array<string, list<array{id: string, title: string, text: string}>> $archiveConcepts */
        $archiveConcepts = [];
        $compared = 0;
        foreach ($archive as $old) {
            $concepts = ConceptText::from($old->content);
            if ($concepts !== []) {
                $archiveConcepts[$old->id] = $concepts;
                $compared += count($concepts);
            }
        }
        if ($compared === 0) {
            return ['status' => 201, 'check' => $this->store($base + [
                'status' => 'not_available', 'reason_code' => 'archive_empty',
                'reason' => "No approved concepts of this client from the last {$windowDays} days exist to compare with. No similarity was computed.",
                'model' => $this->provider->model(), 'compared_against' => 0, 'results' => [],
            ])];
        }

        $model = $this->provider->model();
        try {
            $spent = ['tokens' => 0];
            $this->indexArchive($archiveConcepts, $model, $artifact->client_id, $spent);
            $embedded = $this->provider->embed(array_map(fn (array $c): string => $c['text'], $candidates));
            $spent['tokens'] += $embedded['input_tokens'];
            if (count($embedded['vectors']) !== count($candidates)) {
                throw new \RuntimeException('The provider returned a different number of vectors.');
            }
        } catch (Throwable $e) {
            report($e);
            throw new OriginalityRefused('provider_failed', 502, 'The embedding provider failed; no check was recorded. Try again later.');
        }

        $results = [];
        foreach ($candidates as $i => $candidate) {
            $results[] = $this->score($candidate, $embedded['vectors'][$i], $model, $since, $artifact->lineage_id, $archiveConcepts, (float) $threshold);
        }
        $check = $this->store($base + [
            'status' => 'scored', 'reason_code' => null, 'reason' => null, 'model' => $model, 'compared_against' => $compared, 'results' => $results,
        ]);
        $this->cost->handle(new CostEntry('openai', $model, 'embedding', Usd::of($this->provider->estimateUsd($spent['tokens'])),
            'originality:'.$check->id, stepId: $step->id, runId: $step->run_id, inputTokens: $spent['tokens']));

        return ['status' => 201, 'check' => $check];
    }

    /** @param array<string, mixed> $row */
    private function store(array $row): OriginalityCheck
    {
        $row['id'] = (string) Str::uuid7();
        $row['results'] = json_encode($row['results'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $row['created_at'] = CarbonImmutable::now();
        DB::table('originality_checks')->insert($row);

        return OriginalityCheck::query()->findOrFail($row['id']);
    }

    /**
     * Embeds the archive concepts that have no vector for this model and text yet.
     *
     * @param  array<string, list<array{id: string, title: string, text: string}>>  $archive
     * @param  array{tokens: int}  $spent
     */
    private function indexArchive(array $archive, string $model, string $clientId, array &$spent): void
    {
        $pending = [];
        foreach ($archive as $artifactId => $concepts) {
            foreach ($concepts as $c) {
                $sha = self::sha($model, $c['text']);
                $has = DB::table('embeddings')->where('source_type', 'concept')->where('source_id', $artifactId)->where('model', $model)->where('content_sha256', $sha)->exists();
                if (! $has) {
                    $pending[] = ['artifact' => $artifactId, 'sha' => $sha, 'text' => $c['text']];
                }
            }
        }
        foreach (array_chunk($pending, 50) as $batch) {
            $result = $this->provider->embed(array_map(fn (array $p): string => $p['text'], $batch));
            $spent['tokens'] += $result['input_tokens'];
            $rows = [];
            foreach ($batch as $i => $p) {
                $rows[] = ['id' => (string) Str::uuid7(), 'client_id' => $clientId, 'source_type' => 'concept', 'source_id' => $p['artifact'], 'model' => $model,
                    'content_sha256' => $p['sha'], 'embedding' => '['.implode(',', $result['vectors'][$i]).']', 'created_at' => CarbonImmutable::now()];
            }
            DB::table('embeddings')->insertOrIgnore($rows);
        }
    }

    /**
     * @param  array{id: string, title: string, text: string}  $candidate
     * @param  list<float>  $vector
     * @param  array<string, list<array{id: string, title: string, text: string}>>  $archive
     * @return array<string, mixed>
     */
    private function score(array $candidate, array $vector, string $model, CarbonImmutable $since, string $lineage, array $archive, float $threshold): array
    {
        $literal = '['.implode(',', $vector).']';
        $row = DB::selectOne(
            "select e.source_id, e.content_sha256, 1 - (e.embedding <=> ?::vector) as similarity
             from embeddings e join artifacts a on a.id = e.source_id
             where e.source_type = 'concept' and e.model = ? and a.kind = 'concept' and a.status = 'approved' and a.decided_at >= ? and a.lineage_id <> ?
             order by e.embedding <=> ?::vector, e.source_id limit 1",
            [$literal, $model, $since->utc()->format('Y-m-d H:i:s.u\Z'), $lineage, $literal],
        );
        if ($row === null) {
            return ['concept_id' => $candidate['id'], 'title' => $candidate['title'], 'max_similarity' => null, 'flagged' => false, 'nearest' => null];
        }
        $nearest = null;
        foreach ($archive[(string) $row->source_id] ?? [] as $c) {
            if (self::sha($model, $c['text']) === $row->content_sha256) {
                $nearest = ['artifact_id' => (string) $row->source_id, 'concept_id' => $c['id'], 'title' => $c['title']];
                break;
            }
        }
        $similarity = round(max(-1.0, min(1.0, (float) $row->similarity)), 4);

        return [
            'concept_id' => $candidate['id'], 'title' => $candidate['title'], 'max_similarity' => $similarity,
            'flagged' => $similarity >= $threshold, 'nearest' => $nearest === null ? null : $nearest + ['similarity' => $similarity],
        ];
    }

    private static function sha(string $model, string $text): string
    {
        return hash('sha256', $model."\n".$text);
    }
}
