<?php

declare(strict_types=1);

namespace App\Modules\Research\Http;

use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Research\Application\SharedResearchCache;
use App\Modules\Research\Infrastructure\ResearchSource;
use App\Modules\Shared\Domain\RequestRefused;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `research/cache/lookup` and `research/cache/store` (docs/API-CONTRACTS.md "Cost optimization", `web:read`). */
final readonly class InternalResearchCacheController
{
    public function __construct(private SharedResearchCache $cache) {}

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:2048']]);
        $entry = $this->cache->lookup($data['url']);

        return ApiResponse::ok($entry === null ? ['hit' => false] : ['hit' => true, 'entry' => $entry + ['untrusted' => true]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'url' => ['required', 'string', 'max:2048'], 'final_url' => ['required', 'string', 'max:2048'],
            'fetched_at' => ['required', 'string', 'max:40', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/'], 'content_text' => ['required', 'string'],
        ]);
        // Only what this very step fetched and Laravel recorded may enter the shared cache: the step must
        // be running, and a source it recorded in the last 15 minutes must carry the hash of this text
        // (Laravel computes it; the caller's word is not used). The time and final URL come from that row.
        $claims = AuthenticateCapabilityToken::claims($request);
        $step = $claims->stepId === null ? null : RunStep::query()->find($claims->stepId);
        if (! $step instanceof RunStep || $step->stepStatus() !== StepStatus::Running) {
            return ApiResponse::error('step_not_running', 'The shared cache is written by a running step only.', 409);
        }
        $source = ResearchSource::query()->where('step_id', $step->id)->where('client_id', $step->client_id)
            ->where('url', $data['url'])->where('final_url', $data['final_url'])
            ->where('content_hash', hash('sha256', $data['content_text']))->where('truncated', false)
            ->where('fetched_at', '>=', CarbonImmutable::now()->subMinutes(15))->orderByDesc('fetched_at')->first();
        if ($source === null) {
            return ApiResponse::error('not_cacheable', 'No fetch recorded by this step in the last 15 minutes matches this URL and text.', 422);
        }
        try {
            return ApiResponse::ok($this->cache->store($data['url'], $source->final_url, CarbonImmutable::parse($source->fetched_at), $data['content_text']));
        } catch (RequestRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }
    }
}
