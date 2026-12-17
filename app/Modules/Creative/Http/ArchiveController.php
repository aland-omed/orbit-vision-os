<?php

declare(strict_types=1);

namespace App\Modules\Creative\Http;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Creative\Application\GraphicViews;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\ExportSet;
use App\Modules\Creative\Infrastructure\GeneratedImage;
use App\Modules\Creative\Infrastructure\RenderJob;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Shared\Http\ApiResponse;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * The creative archive (p3.studio_ui, docs/API-CONTRACTS.md "Phase 3 studio UI"): approved and rejected graphic
 * lineages per client with every version, and the history of one asset. Persisted rows only, through the caller's
 * database scope (RLS). Nothing is invented: a lineage without a decided version is not here, an asset without a
 * render, generation or use says so with empty fields.
 */
final class ArchiveController
{
    public const LINEAGES_PER_CLIENT = 25;

    public const CLIENTS = 30;

    public const VERSIONS = 20;

    public const ANCESTOR_DEPTH = 4;

    public function index(): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $rows = Artifact::query()->whereIn('kind', ['graphic', 'carousel'])->orderByDesc('created_at')->limit(1000)->get();
        $byLineage = $rows->groupBy('lineage_id')->filter(
            fn ($versions): bool => $versions->contains(fn (Artifact $a): bool => in_array($a->status, ['approved', 'rejected'], true)),
        );
        $names = Client::query()->whereIn('id', $rows->pluck('client_id')->unique()->all())->pluck('name', 'id');
        $clients = [];
        foreach ($byLineage->groupBy(fn ($versions): string => (string) data_get($versions->first(), 'client_id')) as $clientId => $lineages) {
            $graphics = [];
            foreach ($lineages->take(self::LINEAGES_PER_CLIENT) as $lineageId => $versions) {
                $sorted = $versions->sortByDesc('version')->values();
                $newest = $sorted->first();
                if (! $newest instanceof Artifact) {
                    continue;
                }
                $graphics[] = [
                    'lineage_id' => (string) $lineageId, 'kind' => $newest->kind, 'title' => $newest->title, 'run_id' => $newest->run_id, 'latest_status' => $newest->status,
                    'versions' => $sorted->take(self::VERSIONS)->map(fn (Artifact $a): array => $this->version($a))->all(),
                ];
            }
            $clients[] = ['client_id' => (string) $clientId, 'client_name' => (string) ($names[$clientId] ?? ''), 'graphics' => $graphics];
        }
        usort($clients, fn (array $a, array $b): int => strcmp($a['client_name'], $b['client_name']));

        return ApiResponse::ok(['clients' => array_slice($clients, 0, self::CLIENTS)]);
    }

    public function history(string $asset): JsonResponse
    {
        Gate::authorize(Permission::ViewOffice->value);
        $row = ClientAsset::query()->whereIn('kind', ['generated_image', 'rendered_graphic', 'render_preview', 'image'])->find($asset);
        if (! $row instanceof ClientAsset) {
            return ApiResponse::error('not_found', 'No such image.', 404);
        }
        $job = RenderJob::query()->whereRaw('outputs @> ?::jsonb', [json_encode([['asset_id' => $asset]], JSON_THROW_ON_ERROR)])->orderBy('created_at')->first();
        $generation = GeneratedImage::query()->whereRaw('asset_ids @> ?::jsonb', [json_encode([$asset], JSON_THROW_ON_ERROR)])->orderBy('created_at')->first();
        $jobSpec = $job instanceof RenderJob ? DesignSpec::query()->find($job->design_spec_id) : null;

        // Design specs that rendered or chose the asset, then the graphic versions that name those specs.
        $specs = DesignSpec::query()->where(function ($q) use ($asset, $job): void {
            $q->whereRaw('assets @> ?::jsonb', [json_encode(['logo' => $asset], JSON_THROW_ON_ERROR)])
                ->orWhereRaw('assets @> ?::jsonb', [json_encode(['product' => $asset], JSON_THROW_ON_ERROR)])
                ->orWhereRaw("imagery->'candidate_asset_ids' @> ?::jsonb", [json_encode([$asset], JSON_THROW_ON_ERROR)])
                ->orWhereRaw('imagery @> ?::jsonb', [json_encode(['chosen_asset_id' => $asset], JSON_THROW_ON_ERROR)]);
            if ($job instanceof RenderJob) {
                $q->orWhere('id', $job->design_spec_id);
            }
        })->pluck('artifact_id')->all();
        $usedIn = [];
        foreach (Artifact::query()->whereIn('kind', ['graphic', 'carousel'])->orderByDesc('created_at')->limit(300)->get() as $g) {
            $named = (array) ($g->content['design_spec_artifact_ids'] ?? []);
            if (array_intersect($named, $specs) !== []) {
                $usedIn[] = ['artifact_id' => $g->id, 'kind' => $g->kind, 'version' => $g->version, 'status' => $g->status, 'created_at' => self::iso($g->created_at)];
            }
        }
        $exports = ExportSet::query()->whereRaw('items @> ?::jsonb', [json_encode([['asset_id' => $asset]], JSON_THROW_ON_ERROR)])->orderBy('created_at')->get();

        return ApiResponse::ok([
            'asset' => [
                'id' => (string) $row->getKey(), 'kind' => (string) $row->getAttribute('kind'), 'status' => (string) $row->getAttribute('status'), 'mime' => (string) $row->getAttribute('mime'),
                'width' => (int) $row->getAttribute('width'), 'height' => (int) $row->getAttribute('height'), 'sha256' => (string) $row->getAttribute('sha256'),
                'provenance' => (string) $row->getAttribute('provenance_note'), 'created_at' => self::iso($row->getAttribute('created_at')),
            ],
            'origin' => [
                'type' => $job instanceof RenderJob ? 'render' : ($generation instanceof GeneratedImage ? 'generation' : 'upload'),
                'render_job' => $job instanceof RenderJob ? ['id' => $job->id, 'mode' => $job->mode, 'locale' => $job->locale, 'template_commit' => $job->template_commit, 'design_spec_artifact_id' => $jobSpec?->artifact_id] : null,
                'generation' => $generation instanceof GeneratedImage ? ['id' => $generation->id, 'operation' => $generation->operation, 'model' => $generation->model, 'reference_asset_ids' => $generation->reference_asset_ids, 'created_at' => self::iso($generation->created_at)] : null,
            ],
            'used_in' => $usedIn,
            'exports' => $exports->map(fn (ExportSet $e): array => ['id' => $e->id, 'platform_spec' => $e->platform_spec, 'created_at' => self::iso($e->created_at)])->values()->all(),
            'ancestors' => $this->ancestors($generation instanceof GeneratedImage ? $generation->reference_asset_ids : [], self::ANCESTOR_DEPTH),
        ]);
    }

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private function ancestors(array $ids, int $depth): array
    {
        $out = [];
        $seen = [];
        while ($ids !== [] && $depth-- > 0) {
            $next = [];
            foreach (ClientAsset::query()->whereIn('id', array_values(array_diff($ids, $seen)))->get() as $a) {
                $id = (string) $a->getKey();
                $seen[] = $id;
                $out[] = ['asset_id' => $id, 'relation' => 'reference', 'kind' => (string) $a->getAttribute('kind'), 'status' => (string) $a->getAttribute('status'), 'width' => (int) $a->getAttribute('width'), 'height' => (int) $a->getAttribute('height')];
                $gen = GeneratedImage::query()->whereRaw('asset_ids @> ?::jsonb', [json_encode([$id], JSON_THROW_ON_ERROR)])->first();
                if ($gen instanceof GeneratedImage) {
                    array_push($next, ...$gen->reference_asset_ids);
                }
            }
            $ids = $next;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function version(Artifact $a): array
    {
        $v = GraphicViews::version($a, true);
        unset($v['kind'], $v['title']);

        return $v;
    }

    private static function iso(mixed $at): ?string
    {
        return $at instanceof CarbonInterface ? $at->toImmutable()->utc()->toIso8601ZuluString('microsecond') : null;
    }
}
