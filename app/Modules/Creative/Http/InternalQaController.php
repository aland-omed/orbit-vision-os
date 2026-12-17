<?php

declare(strict_types=1);

namespace App\Modules\Creative\Http;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Creative\Application\CreateTemplateTask;
use App\Modules\Creative\Application\Qa\CheckResult;
use App\Modules\Creative\Application\Qa\RunArtifactQa;
use App\Modules\Creative\Domain\TemplateTaskRefused;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\QaCheck;
use App\Modules\Creative\Infrastructure\QaReview;
use App\Modules\Creative\Infrastructure\RenderJob;
use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** `qa_check`, `qa_view`, `qa_review_record` and `template_request_change` support endpoints (scope `qa:run` / `template:request`). */
final class InternalQaController
{
    private const KINDS = ['design_spec', 'graphic', 'carousel'];

    public function checks(Request $request, RunArtifactQa $qa): JsonResponse
    {
        $artifact = $this->artifact($request, $request->validate(['artifact_id' => ['required', 'uuid']])['artifact_id']);
        if ($artifact instanceof JsonResponse) {
            return $artifact;
        }
        $outcome = $qa->handle($artifact);

        return ApiResponse::ok([
            'artifact_id' => $artifact->id, 'kind' => $artifact->kind, 'status' => $outcome->status, 'passed' => $outcome->passed(), 'error' => $outcome->error,
            'specs' => array_map(fn ($r): array => ['artifact_id' => $r->artifactId, 'title' => $r->title, 'passed' => $r->passed(), 'checks' => array_map(fn (CheckResult $c): array => [
                'check_key' => $c->key, 'passed' => $c->passed, 'summary' => $c->summary, 'items' => self::withoutCrops($c->items),
            ], $r->checks)], $outcome->reports),
            'note' => 'These are deterministic results computed by the platform. A pass does not judge taste, language or culture; that is your review.',
        ]);
    }

    /** The composed PNG of one locale and size, downscaled, for the Reviewer to look at. Records that pixels were served. */
    public function view(Request $request): JsonResponse
    {
        $data = $request->validate(['artifact_id' => ['required', 'uuid'], 'locale' => ['nullable', 'in:ckb,ar,en'], 'size' => ['nullable', 'regex:/^[0-9]{2,4}x[0-9]{2,4}$/']]);
        $claims = AuthenticateCapabilityToken::claims($request);
        $spec = DesignSpec::query()->where('artifact_id', strtolower($data['artifact_id']))->first();
        $step = $claims->stepId === null ? null : RunStep::query()->find($claims->stepId);
        if (! $spec instanceof DesignSpec || ! $step instanceof RunStep || $spec->run_id !== $step->run_id) {
            return ApiResponse::error('not_found', 'No design spec artifact with that id exists in this run.', 404);
        }
        $locale = $data['locale'] ?? $spec->locales[0];
        $size = $data['size'] ?? "{$spec->sizes[0]['w']}x{$spec->sizes[0]['h']}";
        $job = RenderJob::query()->where('design_spec_id', $spec->id)->where('mode', 'compose')->where('status', 'succeeded')->where('locale', $locale)->orderByDesc('created_at')->first();
        $assetId = null;
        foreach ($job instanceof RenderJob ? $job->outputs : [] as $o) {
            if (explode('@', (string) $o['size'])[0] === $size) {
                $assetId = (string) $o['asset_id'];
            }
        }
        $asset = $assetId === null ? null : ClientAsset::query()->where('client_id', $spec->client_id)->where('id', $assetId)->first();
        $png = $asset instanceof ClientAsset ? Storage::disk('local')->get((string) $asset->getAttribute('storage_key')) : null;
        if (! $asset instanceof ClientAsset || ! is_string($png) || hash('sha256', $png) !== $asset->getAttribute('sha256')) {
            return ApiResponse::error('not_found', "There is no composition for {$locale} at {$size}; compose the spec first.", 404);
        }
        $im = @imagecreatefromstring($png);
        if ($im === false) {
            return ApiResponse::error('render_unreadable', 'The stored render could not be decoded.', 500);
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $scale = min(1.0, 1024 / max($w, $h));
        $small = $scale < 1.0 ? imagescale($im, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))) : $im;
        ob_start();
        imagepng($small === false ? $im : $small);
        $out = (string) ob_get_clean();
        Cache::put("qa:viewed:{$claims->stepId}", true, 7200);

        return ApiResponse::ok(['asset_id' => $assetId, 'locale' => $locale, 'size' => $size, 'width_px' => $w, 'height_px' => $h, 'mime' => 'image/png', 'png_base64' => base64_encode($out), 'downscaled' => $scale < 1.0]);
    }

    /** Stores the Reviewer's verdict and findings next to the deterministic checks. */
    public function review(Request $request): JsonResponse
    {
        $data = $request->validate([
            'artifact_id' => ['required', 'uuid'], 'verdict' => ['required', 'in:pass,revise,block'],
            'findings' => ['present', 'array', 'max:20'], 'findings.*.severity' => ['required', 'in:low,medium,high'],
            'findings.*.area' => ['required', 'in:brand,language,culture,facts,layout,other'], 'findings.*.location' => ['required', 'string', 'min:1', 'max:200'],
            'findings.*.issue' => ['required', 'string', 'min:1', 'max:500'], 'findings.*.suggestion' => ['required', 'string', 'min:1', 'max:500'],
            'checks_run' => ['present', 'array', 'max:3'], 'checks_run.*' => ['in:brand,language,culture'], 'needs_native_review' => ['required', 'boolean'],
        ]);
        $key = (string) $request->header('Idempotency-Key');
        if (strlen($key) < 8 || strlen($key) > 200) {
            return ApiResponse::error('invalid_input', 'An Idempotency-Key header of 8 to 200 characters is required.', 422);
        }
        $claims = AuthenticateCapabilityToken::claims($request);
        $artifact = $this->artifact($request, $data['artifact_id']);
        if ($artifact instanceof JsonResponse) {
            return $artifact;
        }
        if (! QaCheck::query()->where('artifact_version_id', $artifact->id)->exists() && $artifact->kind === 'design_spec') {
            return ApiResponse::error('qa_not_run', 'Run qa_check on this artifact first: a review is stored next to the deterministic results.', 409);
        }
        $storedKey = "{$claims->stepId}:{$key}";
        $hash = hash('sha256', (string) json_encode($data, JSON_THROW_ON_ERROR));
        $existing = QaReview::query()->where('idempotency_key', $storedKey)->first();
        if ($existing instanceof QaReview) {
            return $existing->request_hash === $hash ? ApiResponse::ok(self::reviewJson($existing) + ['replayed' => true]) : ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different review.', 409);
        }
        $review = QaReview::query()->create([
            'id' => (string) Str::uuid7(), 'client_id' => $artifact->client_id, 'run_id' => $artifact->run_id, 'step_id' => (string) $claims->stepId, 'artifact_version_id' => $artifact->id,
            'verdict' => $data['verdict'], 'findings' => array_values($data['findings']), 'checks_run' => array_values($data['checks_run']), 'needs_native_review' => (bool) $data['needs_native_review'],
            // Server-determined: true only when qa_view served a composition to this step. The model cannot claim it.
            'pixels_seen' => Cache::has("qa:viewed:{$claims->stepId}"), 'idempotency_key' => $storedKey, 'request_hash' => $hash, 'created_at' => CarbonImmutable::now(),
        ]);

        return ApiResponse::ok(self::reviewJson($review) + ['replayed' => false], 201);
    }

    /** A Codex repair task whose screenshot is the stored render and whose finding comes from the review. */
    public function templateTask(Request $request, CreateTemplateTask $create, DatabaseScope $scope): JsonResponse
    {
        $data = $request->validate([
            'artifact_id' => ['required', 'uuid'], 'locale' => ['nullable', 'in:ckb,ar,en'], 'size' => ['nullable', 'regex:/^[0-9]{2,4}x[0-9]{2,4}$/'],
            'finding' => ['required', 'array'], 'finding.summary' => ['required', 'string', 'max:500'], 'finding.detail' => ['nullable', 'string', 'max:2000'], 'finding.severity' => ['nullable', 'in:low,medium,high'],
        ]);
        $claims = AuthenticateCapabilityToken::claims($request);
        $spec = DesignSpec::query()->where('artifact_id', strtolower($data['artifact_id']))->first();
        $step = $claims->stepId === null ? null : RunStep::query()->find($claims->stepId);
        if (! $spec instanceof DesignSpec || ! $step instanceof RunStep || $spec->run_id !== $step->run_id) {
            return ApiResponse::error('not_found', 'No design spec artifact with that id exists in this run.', 404);
        }
        $locale = $data['locale'] ?? $spec->locales[0];
        $size = $data['size'] ?? "{$spec->sizes[0]['w']}x{$spec->sizes[0]['h']}";
        $job = RenderJob::query()->where('design_spec_id', $spec->id)->where('mode', 'compose')->where('status', 'succeeded')->where('locale', $locale)->orderByDesc('created_at')->first();
        $assetId = null;
        foreach ($job instanceof RenderJob ? $job->outputs : [] as $o) {
            if (explode('@', (string) $o['size'])[0] === $size) {
                $assetId = (string) $o['asset_id'];
            }
        }
        $asset = $assetId === null ? null : ClientAsset::query()->where('client_id', $spec->client_id)->find($assetId);
        $png = $asset === null ? null : Storage::disk('local')->get((string) $asset->getAttribute('storage_key'));
        if (! is_string($png) || strlen($png) > 5 * 1024 * 1024) {
            return ApiResponse::error('no_screenshot', 'A repair needs the stored composition as its screenshot (at most 5 MB); compose the spec first.', 422);
        }
        $template = Template::query()->find($spec->template_id);
        $clientId = $template?->client_id;
        $key = 'qa:'.substr(hash('sha256', $claims->stepId.'|'.$spec->artifact_id.'|'.$locale.'|'.$size.'|'.$data['finding']['summary']), 0, 40);
        $finding = ['summary' => $data['finding']['summary'], 'detail' => $data['finding']['detail'] ?? null, 'locale' => $locale, 'size' => $size, 'severity' => $data['finding']['severity'] ?? 'medium'];
        $finding = array_filter($finding, fn (mixed $v): bool => $v !== null);
        try {
            $result = $scope->runAsOwner(fn (): array => $create->handle($key, null, ['kind' => 'repair', 'template_key' => $spec->template_key, 'client_id' => $clientId, 'finding' => $finding], $png, $step->run_id));
        } catch (TemplateTaskRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }

        return ApiResponse::ok(['task_id' => $result['task']->id, 'status' => $result['task']->status, 'kind' => 'repair', 'template_key' => $spec->template_key, 'created' => $result['created'],
            'note' => 'The task waits for the owner to confirm it before Codex is started; a person then merges or rejects its result. Without a Codex key it stays in labelled test mode.'], $result['created'] ? 201 : 200);
    }

    private function artifact(Request $request, string $id): Artifact|JsonResponse
    {
        $claims = AuthenticateCapabilityToken::claims($request);
        $step = $claims->stepId === null ? null : RunStep::query()->find($claims->stepId);
        $artifact = Artifact::query()->find(strtolower($id));
        if (! $step instanceof RunStep || ! $artifact instanceof Artifact || $artifact->run_id !== $step->run_id || ! in_array($artifact->kind, self::KINDS, true)) {
            return ApiResponse::error('not_found', 'No design spec, graphic or carousel artifact with that id exists in this run.', 404);
        }

        return $artifact;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public static function withoutCrops(array $items): array
    {
        return array_map(function (array $i): array {
            unset($i['evidence']);

            return $i;
        }, $items);
    }

    /** @return array<string, mixed> */
    private static function reviewJson(QaReview $r): array
    {
        return ['id' => $r->id, 'artifact_id' => $r->artifact_version_id, 'verdict' => $r->verdict, 'findings' => $r->findings, 'checks_run' => $r->checks_run, 'needs_native_review' => $r->needs_native_review, 'pixels_seen' => $r->pixels_seen, 'created_at' => $r->created_at->toIso8601String()];
    }
}
