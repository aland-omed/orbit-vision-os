<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Creative\Domain\DesignSpecRefused;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\ExportSet;
use App\Modules\Creative\Infrastructure\RenderJob;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The export set of an approved `graphic` or `carousel` for one platform spec (config `orbit.exports.platform_specs`):
 * for every design spec the artifact names and every locale, the newest successful full-size composition at each size
 * the platform wants. A size that was not composed is listed as missing, never faked. Creating the set is the owner's
 * act: the rendered outputs it contains become approved assets. One set per artifact and platform spec; asking again
 * returns it.
 */
final readonly class CreateExportSet
{
    /** @return array<string, array{label: string, sizes: list<string>, format: string}> */
    public static function platformSpecs(): array
    {
        /** @var array<string, array{label: string, sizes: list<string>, format: string}> */
        return (array) config('orbit.exports.platform_specs');
    }

    /** @throws DesignSpecRefused */
    public function handle(string $userId, string $artifactId, string $platformSpec): ExportSet
    {
        $spec = self::platformSpecs()[$platformSpec] ?? null;
        if ($spec === null) {
            throw new DesignSpecRefused('invalid_input', 422, 'Unknown platform spec '.$platformSpec.'; known: '.implode(', ', array_keys(self::platformSpecs())).'.');
        }
        $artifact = Artifact::query()->whereIn('kind', ['graphic', 'carousel'])->find($artifactId);
        if (! $artifact instanceof Artifact) {
            throw new DesignSpecRefused('not_found', 404, 'No graphic or carousel artifact with that id.');
        }
        if ($artifact->status !== 'approved') {
            throw new DesignSpecRefused('not_approved', 409, 'An export set is made only from an approved graphic; this one is '.$artifact->status.'.');
        }

        return DB::transaction(function () use ($userId, $artifact, $platformSpec, $spec): ExportSet {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ["export-set:{$artifact->id}:{$platformSpec}"]);
            $existing = ExportSet::query()->where('artifact_id', $artifact->id)->where('platform_spec', $platformSpec)->first();
            if ($existing instanceof ExportSet) {
                return $existing;
            }
            $client = Client::query()->find($artifact->client_id);
            $slug = Str::slug((string) ($client->name ?? 'client')) ?: 'client';
            /** @var list<string> $specIds */
            $specIds = array_values(array_map('strval', (array) ($artifact->content['design_spec_artifact_ids'] ?? [])));
            $items = [];
            $missing = [];
            foreach ($specIds as $n => $specArtifactId) {
                $design = DesignSpec::query()->where('artifact_id', $specArtifactId)->first();
                if (! $design instanceof DesignSpec) {
                    continue;
                }
                foreach ($design->locales as $locale) {
                    $outputs = [];
                    foreach (RenderJob::query()->where('design_spec_id', $design->id)->where('mode', 'compose')->where('locale', $locale)->where('status', 'succeeded')->orderBy('created_at')->get() as $job) {
                        foreach ($job->outputs as $o) {
                            $outputs[explode('@', (string) $o['size'])[0]] = $o;
                        }
                    }
                    foreach ($spec['sizes'] as $size) {
                        $o = $outputs[$size] ?? null;
                        if ($o === null) {
                            $missing[] = ['design_spec_artifact_id' => $specArtifactId, 'locale' => $locale, 'size' => $size, 'reason' => 'size_not_composed'];

                            continue;
                        }
                        $position = $artifact->kind === 'carousel' ? $n + 1 : null;
                        $items[] = [
                            'design_spec_artifact_id' => $specArtifactId, 'slide' => $position, 'locale' => $locale, 'size' => $size, 'format' => $spec['format'],
                            'asset_id' => $o['asset_id'], 'sha256' => $o['sha256'], 'width_px' => $o['width_px'], 'height_px' => $o['height_px'],
                            'filename' => $slug.'_'.$design->template_key.($position === null ? '' : '_'.str_pad((string) $position, 2, '0', STR_PAD_LEFT)).'_'.$locale.'_'.$size.'.'.$spec['format'],
                        ];
                    }
                }
            }
            if ($items === []) {
                throw new DesignSpecRefused('nothing_to_export', 422, 'None of the platform spec\'s sizes ('.implode(', ', $spec['sizes']).') were composed for this graphic.');
            }
            $now = CarbonImmutable::now();
            ClientAsset::query()->whereIn('id', array_column($items, 'asset_id'))->where('status', 'review_pending')->update(['status' => 'approved', 'approved_by' => $userId, 'approved_at' => $now]);

            return ExportSet::query()->create([
                'client_id' => $artifact->client_id, 'run_id' => $artifact->run_id, 'artifact_id' => $artifact->id, 'platform_spec' => $platformSpec,
                'items' => $items, 'missing' => $missing, 'created_by' => $userId, 'created_at' => $now,
            ]);
        });
    }
}
