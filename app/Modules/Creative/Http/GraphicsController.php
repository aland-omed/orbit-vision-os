<?php

declare(strict_types=1);

namespace App\Modules\Creative\Http;

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Creative\Application\CreateExportSet;
use App\Modules\Creative\Domain\DesignSpecRefused;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\ExportSet;
use App\Modules\Creative\Infrastructure\RenderJob;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * Creative Studio reads and exports (p3.designer, docs/API-CONTRACTS.md "Phase 3 designer"): design specs with their
 * imagery candidates, compositions per size, the revision rounds of the graphic's approval, and export sets. Persisted
 * rows only; rows come through the caller's database scope. Decisions go through the existing `POST /approvals`.
 */
final class GraphicsController
{
    public const RUNS = 20;

    public function __construct(private readonly WorkflowDefinitions $definitions) {}

    public function index(): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $runIds = DesignSpec::query()->orderByDesc('created_at')->limit(400)->pluck('run_id')->unique()->take(self::RUNS)->values()->all();
        if ($runIds === []) {
            return ApiResponse::ok(['graphics' => [], 'platform_specs' => $this->platformSpecs()]);
        }
        $runs = WorkflowRun::query()->whereIn('id', $runIds)->get()->keyBy('id');
        $names = Client::query()->whereIn('id', $runs->pluck('client_id')->filter()->all())->pluck('name', 'id');
        $specs = DesignSpec::query()->whereIn('run_id', $runIds)->orderBy('created_at')->get();
        $artifacts = Artifact::query()->whereIn('id', $specs->pluck('artifact_id')->all())->get()->keyBy('id');
        $jobs = RenderJob::query()->whereIn('design_spec_id', $specs->pluck('id')->all())->orderBy('created_at')->get()->groupBy('design_spec_id');
        $graphics = Artifact::query()->whereIn('run_id', $runIds)->whereIn('kind', ['graphic', 'carousel'])->orderByDesc('created_at')->get()->groupBy('run_id');
        $approvals = Approval::query()->whereIn('run_id', $runIds)->where('kind', 'graphic')->orderBy('created_at')->get()->groupBy('run_id');
        $exports = ExportSet::query()->whereIn('run_id', $runIds)->orderByDesc('created_at')->get()->groupBy('run_id');
        $gated = RunStep::query()->whereIn('id', $approvals->flatten(1)->pluck('step_id')->all())->get()->keyBy('id');

        $assetIds = [];
        foreach ($specs as $s) {
            $assetIds = [...$assetIds, ...$s->imagery['candidate_asset_ids'] ?? []];
        }
        $assets = ClientAsset::query()->whereIn('id', array_values(array_unique($assetIds)))->get()->keyBy(fn (ClientAsset $a): string => (string) $a->getKey());

        $out = [];
        foreach ($runIds as $runId) {
            $run = $runs->get($runId);
            if (! $run instanceof WorkflowRun) {
                continue;
            }
            // The newest version of each lineage is the design; earlier versions are counted, not repeated.
            $latest = [];
            $versions = [];
            foreach ($specs->where('run_id', $runId) as $s) {
                $a = $artifacts->get($s->artifact_id);
                if (! $a instanceof Artifact) {
                    continue;
                }
                $versions[$a->lineage_id] = ($versions[$a->lineage_id] ?? 0) + 1;
                $latest[$a->lineage_id] = [$s, $a];
            }
            $graphic = ($graphics->get($runId) ?? collect())->first();
            $list = ($approvals->get($runId) ?? collect())->values();
            $gatedStep = $gated->get($list->first()->step_id ?? '');
            $out[] = [
                'run_id' => $runId,
                'client_id' => $run->client_id,
                'client_name' => $run->client_id === null ? null : ($names[$run->client_id] ?? null),
                'definition_key' => $run->definition_key,
                'run_status' => $run->status,
                'brief' => ($first = collect($latest)->first()) === null ? null : $first[0]->brief,
                'specs' => array_values(array_map(fn (array $pair): array => $this->spec($pair[0], $pair[1], $versions[$pair[1]->lineage_id] ?? 1, $jobs->get($pair[0]->id) ?? collect(), $assets), $latest)),
                'graphic' => $graphic instanceof Artifact ? [
                    'artifact_id' => $graphic->id, 'kind' => $graphic->kind, 'title' => $graphic->title, 'status' => $graphic->status, 'version' => $graphic->version,
                    'design_spec_artifact_ids' => $graphic->content['design_spec_artifact_ids'] ?? [], 'caption' => $graphic->content['caption'] ?? null,
                ] : null,
                'revision_rounds_limit' => $this->roundsLimit($gatedStep),
                'revisions' => $list->map(fn (Approval $ap): array => [
                    'approval_id' => $ap->id, 'round' => $ap->round, 'status' => $ap->status, 'reason_code' => $ap->reason_code, 'decision_note' => $ap->decision_note,
                    'created_at' => self::iso($ap->created_at), 'decided_at' => self::iso($ap->decided_at),
                ])->all(),
                'exports' => ($exports->get($runId) ?? collect())->map(fn (ExportSet $e): array => $this->export($e))->values()->all(),
            ];
        }

        return ApiResponse::ok(['graphics' => $out, 'platform_specs' => $this->platformSpecs()]);
    }

    /** Rounds of model work the gated step's definition allows (the original plus its revisions); two by default. */
    private function roundsLimit(?RunStep $step): int
    {
        if (! $step instanceof RunStep) {
            return 2;
        }
        try {
            return $this->definitions->stepFor($step)->maxRevisions() + 1;
        } catch (InvalidArgumentException) {
            return 2;
        }
    }

    public function createExport(Request $request, CreateExportSet $create): JsonResponse
    {
        Gate::authorize(Permission::ApproveCreative->value);
        $data = $request->validate(['artifact_id' => ['required', 'uuid'], 'platform_spec' => ['required', 'string', 'max:40']]);
        try {
            $set = $create->handle((string) $request->user()?->getAuthIdentifier(), $data['artifact_id'], $data['platform_spec']);
        } catch (DesignSpecRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }

        return ApiResponse::ok($this->export($set), 201);
    }

    public function showExport(string $set): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $row = ExportSet::query()->find($set);

        return $row instanceof ExportSet ? ApiResponse::ok($this->export($row)) : ApiResponse::error('not_found', 'No such export set.', 404);
    }

    /** One file of an export set as a download. */
    public function item(string $set, int $index): Response|JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $row = ExportSet::query()->find($set);
        $item = $row instanceof ExportSet ? ($row->items[$index] ?? null) : null;
        if (! is_array($item)) {
            return ApiResponse::error('not_found', 'No such file in the export set.', 404);
        }
        $bytes = $this->bytes((string) $item['asset_id'], (string) $item['sha256']);
        if ($bytes === null) {
            return ApiResponse::error('asset_unavailable', 'The file is missing or does not match its hash.', 410);
        }

        return new Response($bytes, 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment; filename="'.str_replace('"', '', (string) $item['filename']).'"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    /** The whole export set as one zip. */
    public function zip(string $set): Response|JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $row = ExportSet::query()->find($set);
        if (! $row instanceof ExportSet) {
            return ApiResponse::error('not_found', 'No such export set.', 404);
        }
        $path = tempnam(sys_get_temp_dir(), 'orbit-export-');
        $zip = new ZipArchive;
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            return ApiResponse::error('export_failed', 'The zip could not be created.', 500);
        }
        foreach ($row->items as $item) {
            $bytes = $this->bytes((string) $item['asset_id'], (string) $item['sha256']);
            if ($bytes === null) {
                $zip->close();
                @unlink($path);

                return ApiResponse::error('asset_unavailable', 'A file is missing or does not match its hash; the zip was not made.', 410);
            }
            $zip->addFromString((string) $item['filename'], $bytes);
        }
        $zip->close();
        $body = (string) file_get_contents($path);
        @unlink($path);

        return new Response($body, 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="orbit-export-'.$row->platform_spec.'.zip"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    /** An image of the Studio (imagery candidate, draft or composition) for the page. */
    public function assetImage(string $asset): Response|JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $row = ClientAsset::query()->whereIn('kind', ['generated_image', 'rendered_graphic', 'render_preview', 'image'])->find($asset);
        if (! $row instanceof ClientAsset) {
            return ApiResponse::error('not_found', 'No such image.', 404);
        }
        $bytes = $this->bytes((string) $row->getKey(), (string) $row->getAttribute('sha256'));
        if ($bytes === null) {
            return ApiResponse::error('asset_unavailable', 'The file is missing or does not match its hash.', 410);
        }

        return new Response($bytes, 200, ['Content-Type' => (string) $row->getAttribute('mime'), 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=300']);
    }

    private function bytes(string $assetId, string $sha256): ?string
    {
        $row = ClientAsset::query()->find($assetId);
        if (! $row instanceof ClientAsset) {
            return null;
        }
        $bytes = Storage::disk('local')->get((string) $row->getAttribute('storage_key'));

        return is_string($bytes) && hash('sha256', $bytes) === $sha256 && $sha256 === $row->getAttribute('sha256') ? $bytes : null;
    }

    /**
     * @param  Collection<int, RenderJob>  $jobs
     * @param  Collection<string, ClientAsset>  $assets
     * @return array<string, mixed>
     */
    private function spec(DesignSpec $s, Artifact $a, int $versions, $jobs, $assets): array
    {
        $candidates = [];
        foreach ($s->imagery['candidate_asset_ids'] ?? [] as $id) {
            $row = $assets->get($id);
            $candidates[] = $row instanceof ClientAsset
                ? ['asset_id' => $id, 'width' => (int) $row->getAttribute('width'), 'height' => (int) $row->getAttribute('height'), 'status' => (string) $row->getAttribute('status'), 'kind' => (string) $row->getAttribute('kind'), 'provenance' => (string) $row->getAttribute('provenance_note')]
                : ['asset_id' => $id, 'width' => 0, 'height' => 0, 'status' => 'missing', 'kind' => 'unknown', 'provenance' => ''];
        }

        return [
            'artifact_id' => $a->id, 'design_spec_id' => $s->id, 'title' => $a->title, 'version' => $a->version, 'versions' => $versions, 'status' => $a->status,
            'template_key' => $s->template_key, 'template_commit' => $s->template_commit, 'brief' => $s->brief, 'locales' => $s->locales, 'sizes' => $s->sizes,
            'slots' => $s->slots, 'assets' => $s->assets,
            'imagery' => ['candidates' => $candidates, 'chosen_asset_id' => $s->imagery['chosen_asset_id'] ?? null, 'notes' => $s->imagery['notes'] ?? null],
            'created_at' => self::iso($s->created_at),
            'renders' => $jobs->map(fn (RenderJob $j): array => [
                'job_id' => $j->id, 'mode' => $j->mode, 'locale' => $j->locale, 'status' => $j->status, 'template_commit' => $j->template_commit,
                'outputs' => $j->outputs, 'warnings' => $j->warnings, 'a11y_text' => $j->a11y_text, 'assets_bound' => $j->assets_bound,
                'error_code' => $j->error_code, 'error' => $j->error_message, 'created_at' => self::iso($j->created_at),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function export(ExportSet $e): array
    {
        $spec = CreateExportSet::platformSpecs()[$e->platform_spec] ?? null;

        return [
            'id' => $e->id, 'artifact_id' => $e->artifact_id, 'platform_spec' => $e->platform_spec, 'label' => $spec['label'] ?? $e->platform_spec,
            'items' => array_map(fn (array $i): array => $i, $e->items), 'missing' => $e->missing, 'created_at' => self::iso($e->created_at),
        ];
    }

    /** @return list<array{key: string, label: string, sizes: list<string>, format: string}> */
    private function platformSpecs(): array
    {
        $out = [];
        foreach (CreateExportSet::platformSpecs() as $key => $s) {
            $out[] = ['key' => $key, 'label' => $s['label'], 'sizes' => $s['sizes'], 'format' => $s['format']];
        }

        return $out;
    }

    private static function iso(?CarbonInterface $at): ?string
    {
        return $at?->toImmutable()->utc()->toIso8601ZuluString('microsecond');
    }
}
