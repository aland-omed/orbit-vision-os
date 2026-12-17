<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Creative\Domain\TemplateTaskRefused;
use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Creative\Infrastructure\TemplatesRepo;
use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Creative\Jobs\RunTemplateTaskJob;
use App\Modules\Knowledge\Infrastructure\BrandKit;
use App\Modules\Policy\Application\EmergencyStop;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Creates a `template_tasks` row (kind build, repair, variant or lint) and queues it. The spec that Codex will
 * see is built here, from the approved brand kit and the request, and nowhere else: Codex never sees client
 * facts beyond the brand kit and the design spec (docs/PRINCIPLES.md section 8). Idempotent on the caller's key.
 */
final readonly class CreateTemplateTask
{
    private const DEFAULT_SIZES = [[1080, 1080], [1080, 1350], [1080, 1920]];

    /** Open repair tasks an agent may have per run, and per day across the agency (p8.security M6). */
    public const AGENT_REPAIRS_PER_RUN = 3;

    public const AGENT_REPAIRS_PER_DAY = 10;

    public function __construct(private TemplatesRepo $repo, private EmergencyStop $stop) {}

    /**
     * @param  array<string, mixed>  $in  validated request fields
     * @param  string|null  $screenshot  raw bytes of an uploaded PNG or JPEG
     * @return array{task: TemplateTask, created: bool}
     */
    public function handle(string $idempotencyKey, ?string $userId, array $in, ?string $screenshot, ?string $agentRunId = null): array
    {
        $agent = $agentRunId !== null;
        $kind = (string) $in['kind'];
        $key = (string) $in['template_key'];
        $clientId = isset($in['client_id']) ? strtolower((string) $in['client_id']) : null;

        $hash = hash('sha256', (string) json_encode([
            'kind' => $kind, 'template_key' => $key, 'client_id' => $clientId, 'template_kind' => $in['template_kind'] ?? null,
            'instruction' => $in['instruction'] ?? null, 'source_key' => $in['source_key'] ?? null, 'finding' => $in['finding'] ?? null,
            'screenshot' => $screenshot === null ? null : hash('sha256', $screenshot),
        ], JSON_THROW_ON_ERROR));
        $existing = TemplateTask::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing !== null) {
            return $this->replay($existing, $hash);
        }

        $paused = $this->stop->activeFor(isset($in['client_id']) ? strtolower((string) $in['client_id']) : null);
        if ($paused !== null) {
            throw new TemplateTaskRefused('ai_paused', 409, 'The emergency stop is on; no template task is created until the owner resumes.');
        }
        if ($agent) {
            $this->assertAgentCaps((string) $agentRunId);
        }
        if (! $this->repo->exists()) {
            throw new TemplateTaskRefused('repo_missing', 503, 'services/templates-repo does not exist; run make templates-repo.');
        }
        try {
            $base = $this->repo->head();
        } catch (RuntimeException $e) {
            throw new TemplateTaskRefused('repo_unavailable', 503, $e->getMessage());
        }

        $exists = fn (string $k): bool => $this->repo->fileExistsAt($base, "templates/{$k}/template.json");
        $templateKind = (string) ($in['template_kind'] ?? '');
        $meta = null;
        if (in_array($kind, ['repair', 'lint', 'variant'], true)) {
            $source = $kind === 'variant' ? (string) ($in['source_key'] ?? '') : $key;
            if ($source === '' || ! $exists($source)) {
                throw new TemplateTaskRefused('template_not_found', 404, "No template {$source} exists at the repository head.");
            }
            $meta = json_decode((string) $this->repo->readFileAt($base, "templates/{$source}/template.json"), true);
            $templateKind = is_array($meta) && is_string($meta['kind'] ?? null) ? $meta['kind'] : $templateKind;
        }
        if (in_array($kind, ['build', 'variant'], true) && $exists($key)) {
            throw new TemplateTaskRefused('template_exists', 422, "Template {$key} already exists; a build or variant needs a new key.");
        }
        if ($kind === 'build' && ($templateKind === '' || $clientId === null)) {
            throw new TemplateTaskRefused('invalid_input', 422, 'A build needs template_kind and client_id (its approved brand kit is the input).');
        }
        if ($kind === 'repair' && ($screenshot === null || ! is_array($in['finding'] ?? null))) {
            throw new TemplateTaskRefused('no_screenshot', 422, 'A repair needs the reviewer finding and its screenshot.');
        }

        $brandKit = null;
        if ($clientId !== null) {
            if (Client::query()->find($clientId) === null) {
                throw new TemplateTaskRefused('not_found', 404, 'No such client.');
            }
            $kit = BrandKit::query()->where('client_id', $clientId)->where('status', 'approved')->orderByDesc('approved_at')->orderByDesc('id')->first();
            if ($kit === null && $kind === 'build') {
                throw new TemplateTaskRefused('brand_kit_not_approved', 422, 'The client has no approved brand kit to build from.');
            }
            // Brand kit fields only: no client name, no facts, no assets.
            $brandKit = $kit === null ? null : [
                'colors' => (array) $kit->colors, 'typography' => (array) $kit->typography, 'tone' => (string) $kit->tone,
                'languages' => array_values(array_intersect(['ckb', 'ar', 'en'], (array) $kit->languages)),
                'restrictions' => $kit->restrictions, 'disclaimers' => $kit->disclaimers,
            ];
        }

        $sizeSource = is_array($meta) && is_array($meta['sizes'] ?? null) ? $meta['sizes'] : null;
        $sizes = $sizeSource === null ? self::DEFAULT_SIZES : array_map(static fn (array $s): array => [(int) $s['w'], (int) $s['h']], $sizeSource);
        $fixtureSource = $kind === 'variant' ? (string) $in['source_key'] : $key;
        $fixture = in_array($kind, ['repair', 'lint', 'variant'], true) ? json_decode((string) $this->repo->readFileAt($base, "templates/{$fixtureSource}/fixture.json"), true) : null;
        $spec = array_filter([
            'template_key' => $key,
            'template_kind' => $templateKind,
            'languages' => ['ckb', 'ar', 'en'],
            'sizes' => $sizes,
            'brand_kit' => $brandKit,
            'instruction' => isset($in['instruction']) ? (string) $in['instruction'] : null,
            'source_key' => $kind === 'variant' ? (string) $in['source_key'] : null,
            'finding' => is_array($in['finding'] ?? null) ? $in['finding'] : null,
            'fixture_params' => is_array($fixture) && strlen((string) json_encode($fixture)) < 20_000 ? $fixture : null,
        ], static fn (mixed $v, string $k): bool => $v !== null || $k === 'brand_kit', ARRAY_FILTER_USE_BOTH);

        $id = (string) Str::uuid7();
        $templateId = Template::query()->where('key', $key)->when($clientId === null, fn ($q) => $q->whereNull('client_id'), fn ($q) => $q->where('client_id', $clientId))->value('id');
        try {
            $task = TemplateTask::query()->create([
                'id' => $id, 'client_id' => $clientId, 'template_id' => $templateId, 'template_key' => $key, 'template_kind' => $templateKind, 'kind' => $kind,
                'status' => $agent ? 'awaiting_owner' : 'queued', 'origin' => $agent ? 'agent' : 'owner', 'run_id' => $agentRunId,
                // An owner's own upload may go to Codex; a composed client graphic found by an agent does not unless the owner confirms it.
                'screenshot_allowed' => ! $agent && $screenshot !== null,
                'idempotency_key' => $idempotencyKey, 'request_hash' => $hash, 'spec' => $spec,
                'screenshot_path' => $screenshot === null ? null : TemplateTask::screenshotPath($id),
                'base_commit' => $base, 'branch' => $this->repo->branch($id), 'requested_by' => $userId,
            ]);
        } catch (UniqueConstraintViolationException) {
            $raced = TemplateTask::query()->where('idempotency_key', $idempotencyKey)->firstOrFail();

            return $this->replay($raced, $hash);
        }
        if ($screenshot !== null) {
            Storage::disk('local')->put(TemplateTask::screenshotPath($id), $screenshot);
        }
        if (! $agent) {
            RunTemplateTaskJob::dispatch($task->id)->afterCommit();
        }

        return ['task' => $task, 'created' => true];
    }

    /** An agent cannot flood Codex: three open repairs per run, ten a day. Open means waiting for the owner, queued or running. */
    private function assertAgentCaps(string $runId): void
    {
        $open = TemplateTask::query()->where('origin', 'agent')->whereIn('status', ['awaiting_owner', 'queued', 'running']);
        if ((clone $open)->where('run_id', $runId)->count() >= self::AGENT_REPAIRS_PER_RUN) {
            throw new TemplateTaskRefused('repair_cap_run', 429, 'This run already has '.self::AGENT_REPAIRS_PER_RUN.' open repair tasks; the owner must decide them first.');
        }
        if ((clone $open)->where('created_at', '>=', now()->subDay())->count() >= self::AGENT_REPAIRS_PER_DAY) {
            throw new TemplateTaskRefused('repair_cap_day', 429, 'The agency already has '.self::AGENT_REPAIRS_PER_DAY.' agent-created repair tasks open today.');
        }
    }

    /** @return array{task: TemplateTask, created: bool} */
    private function replay(TemplateTask $existing, string $hash): array
    {
        if (! hash_equals($existing->request_hash, $hash)) {
            throw new TemplateTaskRefused('idempotency_conflict', 409, 'This Idempotency-Key was used for a different task.');
        }

        return ['task' => $existing, 'created' => false];
    }
}
