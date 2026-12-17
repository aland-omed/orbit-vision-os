<?php

declare(strict_types=1);

namespace App\Modules\Research\Application;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Policy\Domain\OwnerUrls;
use App\Modules\Policy\Domain\WebDomainPolicy;
use App\Modules\Research\Domain\FetchRecord;
use App\Modules\Research\Domain\FetchRefused;
use App\Modules\Research\Infrastructure\ResearchSource;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records one `web_fetch` the agent service made (docs/API-CONTRACTS.md section B, research/fetch),
 * before the fetched text may reach the model. Laravel is the last check of the web domain policy:
 * both the requested and the final URL must be on it, or nothing is recorded and the tool returns
 * no text. Client, run and step come from the token, never from the body. Runs under the token's
 * client scope (RLS); the row is append-only.
 *
 * Idempotent: the key is namespaced by the step (`sha256(step:<id>:<key>)`); the same key and body
 * return the first answer, a different body is an IdempotencyConflict.
 */
final class RecordFetch
{
    /**
     * @return array{status: int, data: array{source_id: string, url: string, final_url: string, fetched_at: string, trust_tier: string, content_hash: string, seen_before: bool}}
     *
     * @throws FetchRefused
     * @throws IdempotencyConflict
     */
    public function handle(CapabilityClaims $claims, FetchRecord $record, string $idempotencyKey): array
    {
        if ($claims->stepId === null || $claims->runId === null || $claims->clientId === null) {
            throw new FetchRefused('forbidden', 403, 'Fetches are recorded for role steps only.');
        }
        $extra = OwnerUrls::hosts(WorkflowRun::query()->find($claims->runId)?->trigger);
        foreach ([$record->url, $record->finalUrl] as $url) {
            $host = WebDomainPolicy::hostOf($url);
            if ($host === null || WebDomainPolicy::matchedDomain($host, $extra) === null) {
                throw new FetchRefused('domain_policy', 403, 'The URL is outside the web domain policy; nothing was recorded.');
            }
        }
        $finalHost = (string) WebDomainPolicy::hostOf($record->finalUrl);
        $tier = WebDomainPolicy::trustTier((string) WebDomainPolicy::matchedDomain($finalHost, $extra));
        $key = hash('sha256', "step:{$claims->stepId}:{$idempotencyKey}");
        $requestHash = $record->hash();

        return DB::transaction(function () use ($claims, $record, $key, $requestHash, $finalHost, $tier): array {
            // The step row lock serializes this step's records (cap and replay checks).
            $step = RunStep::query()->lockForUpdate()->find($claims->stepId);
            $existing = ResearchSource::query()->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if (! hash_equals($existing->request_hash, $requestHash)) {
                    throw new IdempotencyConflict('This Idempotency-Key was used for a different fetch record.');
                }

                return ['status' => 200, 'data' => self::answer($existing, self::seenBefore($existing))];
            }
            if (! $step instanceof RunStep || $step->stepStatus() !== StepStatus::Running) {
                throw new FetchRefused('step_not_running', 409, 'The step is not running.');
            }
            $max = (int) config('orbit.research_sources.max_fetches_per_step', 60);
            if (ResearchSource::query()->where('step_id', $step->id)->count() >= $max) {
                throw new FetchRefused('fetch_limit', 409, "A step may record at most {$max} fetches.");
            }
            $id = (string) Str::uuid7();
            DB::table('research_sources')->insert([
                'id' => $id,
                'client_id' => $step->client_id,
                'run_id' => $step->run_id,
                'step_id' => $step->id,
                'url' => $record->url,
                'final_url' => $record->finalUrl,
                'host' => $finalHost,
                'fetched_at' => $record->fetchedAt->utc()->format('Y-m-d H:i:s.u\Z'),
                'http_status' => $record->httpStatus,
                'content_type' => $record->contentType,
                'content_hash' => $record->contentSha256,
                'byte_length' => $record->byteLength,
                'truncated' => $record->truncated,
                'trust_tier' => $tier,
                'content_ref' => null,
                'idempotency_key' => $key,
                'request_hash' => $requestHash,
            ]);
            $source = ResearchSource::query()->findOrFail($id);

            return ['status' => 201, 'data' => self::answer($source, self::seenBefore($source))];
        });
    }

    /** The client recorded the same final URL with the same content before this row (uuid v7 ids are time-ordered). */
    private static function seenBefore(ResearchSource $source): bool
    {
        return ResearchSource::query()->where('final_url', $source->final_url)->where('content_hash', $source->content_hash)
            ->where('id', '<', $source->id)->exists();
    }

    /** @return array{source_id: string, url: string, final_url: string, fetched_at: string, trust_tier: string, content_hash: string, seen_before: bool} */
    private static function answer(ResearchSource $source, bool $seenBefore): array
    {
        return [
            'source_id' => $source->id,
            'url' => $source->url,
            'final_url' => $source->final_url,
            'fetched_at' => $source->fetched_at->utc()->toIso8601ZuluString('microsecond'),
            'trust_tier' => $source->trust_tier,
            'content_hash' => $source->content_hash,
            'seen_before' => $seenBefore,
        ];
    }
}
