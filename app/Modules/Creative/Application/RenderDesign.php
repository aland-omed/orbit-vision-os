<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Creative\Domain\DesignSpecContent;
use App\Modules\Creative\Domain\DesignSpecRefused;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\RenderJob;
use App\Modules\Creative\Infrastructure\RenderServiceClient;
use App\Modules\Creative\Infrastructure\RenderServiceError;
use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * `render_compose` and `render_preview` (docs/API-CONTRACTS.md, "Phase 3 designer"). Laravel owns the request: the
 * text, template commit, sizes and asset bindings come from the stored design spec, never from the model, and the
 * render service composes everything (docs/PRINCIPLES.md section 9). A composition renders every locale and size of the spec
 * at the template's scale; a preview renders one locale and one size at scale 1. Each locale is one `render_jobs`
 * row (failures included) and each output a `client_assets` row. Idempotent per key and locale.
 */
final readonly class RenderDesign
{
    public const MAX_JOBS_PER_STEP = 40;

    public const ASSET_URL_TTL_SECONDS = 300;

    public function __construct(private RenderServiceClient $render) {}

    /**
     * @param  array{artifact_id: string, mode: string, locale?: string|null, size?: string|null, idempotency_key: string}  $in
     * @return array{jobs: list<array<string, mixed>>, replayed: bool}
     *
     * @throws DesignSpecRefused
     */
    public function handle(CapabilityClaims $claims, array $in): array
    {
        if ($claims->stepId === null || $claims->clientId === null) {
            throw new DesignSpecRefused('forbidden', 403, 'Render tools run inside a client step.');
        }
        $step = RunStep::query()->find($claims->stepId);
        if (! $step instanceof RunStep || $step->status !== 'running') {
            throw new DesignSpecRefused('step_not_running', 409, 'The step is not running.');
        }
        $preview = $in['mode'] === 'preview';
        $spec = DesignSpec::query()->where('artifact_id', strtolower($in['artifact_id']))->first();
        if (! $spec instanceof DesignSpec || $spec->run_id !== $step->run_id) {
            throw new DesignSpecRefused('not_found', 404, 'No design spec artifact with that id exists in this run.');
        }

        $locales = $spec->locales;
        if (($in['locale'] ?? null) !== null) {
            if (! in_array($in['locale'], $locales, true)) {
                throw new DesignSpecRefused('invalid_input', 422, "The design spec has no locale {$in['locale']}.");
            }
            $locales = [$in['locale']];
        }
        $sizes = $spec->sizes;
        if (($in['size'] ?? null) !== null) {
            $sizes = array_values(array_filter($sizes, fn (array $s): bool => "{$s['w']}x{$s['h']}" === $in['size']));
            if ($sizes === []) {
                throw new DesignSpecRefused('invalid_input', 422, "The design spec has no size {$in['size']}.");
            }
        }
        if ($preview) {
            $locales = [$locales[0]];
            $sizes = [$sizes[0]];
        }

        $template = Template::query()->findOrFail($spec->template_id);
        $scale = $preview ? 1 : max(1, min(3, (int) ($template->meta['scale'] ?? 2)));
        $requestHash = hash('sha256', json_encode([$spec->artifact_id, $in['mode'], $spec->template_commit, $sizes, $scale], JSON_THROW_ON_ERROR));

        $jobs = [];
        $replayed = true;
        foreach ($locales as $locale) {
            $key = $in['idempotency_key'].':'.$locale;
            $existing = RenderJob::query()->where('idempotency_key', $key)->first();
            if ($existing instanceof RenderJob) {
                if ($existing->request_hash !== $requestHash) {
                    throw new IdempotencyConflict("Idempotency key {$key} was used for a different render.");
                }
                $jobs[] = $this->answer($existing);

                continue;
            }
            $replayed = false;
            if (RenderJob::query()->where('step_id', $step->id)->count() >= self::MAX_JOBS_PER_STEP) {
                throw new DesignSpecRefused('limit_reached', 409, 'This step has used its '.self::MAX_JOBS_PER_STEP.' render calls.');
            }
            $jobs[] = $this->answer($this->renderLocale($step, $spec, $template, $locale, $sizes, $scale, $preview, $key, $requestHash));
        }

        return ['jobs' => $jobs, 'replayed' => $replayed];
    }

    /** @param list<array{w: int, h: int}> $sizes */
    private function renderLocale(RunStep $step, DesignSpec $spec, Template $template, string $locale, array $sizes, int $scale, bool $preview, string $key, string $requestHash): RenderJob
    {
        $started = hrtime(true);
        $base = ['id' => (string) Str::uuid7(), 'client_id' => $spec->client_id, 'run_id' => $step->run_id, 'step_id' => $step->id, 'design_spec_id' => $spec->id,
            'mode' => $preview ? 'preview' : 'compose', 'locale' => $locale, 'template_commit' => $spec->template_commit, 'idempotency_key' => $key, 'request_hash' => $requestHash];
        $failed = fn (string $code, string $message): RenderJob => RenderJob::query()->create($base + [
            'status' => 'failed', 'outputs' => [], 'a11y_text' => [], 'warnings' => [], 'assets_bound' => [], 'error_code' => $code, 'error_message' => mb_substr($message, 0, 500),
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000), 'created_at' => CarbonImmutable::now(),
        ]);

        try {
            $request = $this->request($step, $spec, $locale, $sizes, $scale);
        } catch (DesignSpecRefused $e) {
            return $failed($e->errorCode, $e->getMessage());
        }
        try {
            $response = $this->render->render($request['payload'], $preview);
        } catch (RenderServiceError $e) {
            return $failed($e->errorCode, $e->getMessage());
        }

        $disk = Storage::disk('local');
        $written = [];
        try {
            return DB::transaction(function () use ($response, $spec, $template, $locale, $preview, $base, $started, $request, $disk, &$written): RenderJob {
                $outputs = [];
                $now = CarbonImmutable::now();
                foreach ((array) ($response['outputs'] ?? []) as $o) {
                    $png = base64_decode((string) ($o['png_base64'] ?? ''), true);
                    $info = $png === false ? false : @getimagesizefromstring($png);
                    if ($png === false || $info === false || $info['mime'] !== 'image/png' || $info[0] !== (int) $o['width_px'] || $info[1] !== (int) $o['height_px']) {
                        throw new DesignSpecRefused('render_failed', 502, 'The render service returned an output that is not a PNG of its declared size.');
                    }
                    $id = (string) Str::uuid7();
                    $kind = $preview ? 'render_preview' : 'rendered_graphic';
                    $path = "orbit/{$spec->client_id}/renders/{$id}.png";
                    if (! $disk->put($path, $png)) {
                        throw new DesignSpecRefused('storage_failed', 500, 'The render output could not be stored.');
                    }
                    $written[] = $path;
                    chmod($disk->path($path), 0600);
                    $sha = hash('sha256', $png);
                    ClientAsset::query()->create([
                        'id' => $id, 'client_id' => $spec->client_id, 'storage_key' => $path, 'sha256' => $sha, 'original_sha256' => $sha, 'mime' => 'image/png',
                        'width' => $info[0], 'height' => $info[1], 'byte_length' => strlen($png), 'kind' => $kind, 'status' => 'review_pending', 'created_by' => null, 'created_at' => $now,
                        'provenance_note' => ($preview ? 'Low-resolution draft' : 'Composition')." of design spec {$spec->artifact_id} by render service: template {$template->key} at {$spec->template_commit}, locale {$locale}, size {$o['size']}"
                            .($request['bound'] === [] ? '' : '; bound assets '.implode(', ', array_map(fn (array $b): string => "{$b['key']}={$b['asset_id']} (sha256 {$b['sha256']})", $request['bound']))).'. Not reviewed; not approved for publishing.',
                    ]);
                    $outputs[] = ['size' => (string) $o['size'], 'asset_id' => $id, 'width_px' => $info[0], 'height_px' => $info[1], 'sha256' => $sha,
                        'assets' => array_values((array) ($o['assets'] ?? [])), 'layout' => array_values((array) ($o['layout'] ?? []))];
                }
                if ($outputs === []) {
                    throw new DesignSpecRefused('render_failed', 502, 'The render service returned no output.');
                }

                return RenderJob::query()->create($base + [
                    'status' => 'succeeded', 'outputs' => $outputs, 'a11y_text' => (array) ($response['a11y_text'] ?? []), 'warnings' => array_values(array_map('strval', (array) ($response['warnings'] ?? []))),
                    'assets_bound' => $request['bound'], 'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000), 'created_at' => $now,
                ]);
            });
        } catch (DesignSpecRefused $e) {
            foreach ($written as $path) {
                $disk->delete($path);
            }

            return $failed($e->errorCode, $e->getMessage());
        } catch (Throwable $e) {
            foreach ($written as $path) {
                $disk->delete($path);
            }
            throw $e;
        }
    }

    /**
     * The render service request for one locale. Text, colours and layout come from the spec; the dir of each slot
     * follows the locale (ckb and ar right to left). Assets are signed https URLs on the configured asset origin.
     *
     * @param  list<array{w: int, h: int}>  $sizes
     * @return array{payload: array<string, mixed>, bound: list<array{key: string, asset_id: string, sha256: string}>}
     */
    private function request(RunStep $step, DesignSpec $spec, string $locale, array $sizes, int $scale): array
    {
        $dir = DesignSpecContent::DIR[$locale];
        $params = [];
        foreach ($spec->slots[$locale] as $name => $text) {
            $params[$name] = ['text' => $text, 'lang' => $locale, 'dir' => $dir];
        }
        if ($spec->colors !== null) {
            $params['colors'] = $spec->colors;
        }
        if ($spec->layout !== null) {
            $params['layout'] = $spec->layout;
        }

        $assets = [];
        $bound = [];
        foreach (['logo', 'product'] as $slot) {
            $id = $spec->assets[$slot] ?? null;
            if ($id === null) {
                continue;
            }
            $row = ClientAsset::query()->find($id);
            if (! $row instanceof ClientAsset || $row->getAttribute('client_id') !== $spec->client_id) {
                throw new DesignSpecRefused('asset_not_found', 404, "Asset {$id} ({$slot}) is not available to this client.");
            }
            $origin = rtrim((string) config('orbit.render.asset_origin'), '/');
            if (! str_starts_with($origin, 'https://')) {
                throw new DesignSpecRefused('assets_unavailable', 409, 'This design binds a logo or product image, but no https asset origin is configured (ORBIT_RENDER_ASSET_ORIGIN), so the render service cannot fetch it. Nothing was rendered; assets are never inlined or sent over plain http.');
            }
            $path = URL::temporarySignedRoute('internal.render.asset', CarbonImmutable::now()->addSeconds(self::ASSET_URL_TTL_SECONDS), ['asset' => $id, 'step' => $step->id], absolute: false);
            $assets[] = [
                'key' => $slot, 'signed_url' => $origin.$path, 'sha256' => (string) $row->getAttribute('sha256'), 'mime' => (string) $row->getAttribute('mime'),
                'width' => (int) $row->getAttribute('width'), 'height' => (int) $row->getAttribute('height'), 'byte_length' => (int) $row->getAttribute('byte_length'),
            ];
            $bound[] = ['key' => $slot, 'asset_id' => (string) $id, 'sha256' => (string) $row->getAttribute('sha256')];
        }

        return [
            'payload' => [
                'template_key' => $spec->template_key, 'template_version' => $spec->template_commit, 'params' => $params,
                'sizes' => array_map(fn (array $s): array => ['w' => $s['w'], 'h' => $s['h'], 'scale' => $scale], $sizes),
                'locale' => $locale, 'dir' => $dir, 'assets' => $assets, 'run_id' => $step->run_id, 'step_id' => $step->id, 'client_id' => $spec->client_id,
            ],
            'bound' => $bound,
        ];
    }

    /** @return array<string, mixed> */
    private function answer(RenderJob $job): array
    {
        return [
            'job_id' => $job->id, 'design_spec_id' => $job->design_spec_id, 'mode' => $job->mode, 'locale' => $job->locale, 'status' => $job->status,
            'outputs' => $job->outputs, 'a11y_text' => $job->a11y_text, 'warnings' => $job->warnings, 'assets_bound' => $job->assets_bound,
            'error_code' => $job->error_code, 'error' => $job->error_message, 'duration_ms' => $job->duration_ms,
        ];
    }
}
