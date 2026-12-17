<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Creative\Application\Qa\CheckResult;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\QaCheck;
use App\Modules\Creative\Infrastructure\RenderJob;
use Carbon\CarbonImmutable;

/**
 * Read models of a graphic or carousel version for the Director design preview and the Archive page (p3.studio_ui):
 * the design specs it names, the newest succeeded composition per locale and size, and the deterministic QA status of
 * each spec. Stored rows only, read through the caller's database scope.
 */
final class GraphicViews
{
    public const MAX_SLIDES = 12;

    public const MAX_SIZES = 24;

    /** @return array<string, mixed> */
    public static function version(Artifact $graphic, bool $withCommit): array
    {
        /** @var list<string> $ids */
        $ids = array_slice(array_map('strval', (array) ($graphic->content['design_spec_artifact_ids'] ?? [])), 0, self::MAX_SLIDES);
        $slides = [];
        foreach ($ids as $id) {
            $artifact = Artifact::query()->find($id);
            $design = DesignSpec::query()->where('artifact_id', $id)->first();
            if (! $artifact instanceof Artifact || ! $design instanceof DesignSpec) {
                continue;
            }
            $slide = [
                'artifact_id' => $artifact->id,
                'title' => mb_substr($artifact->title, 0, 200),
                'version' => $artifact->version,
                'template_key' => $design->template_key,
                'locales' => $design->locales,
                'qa' => self::qa($artifact->id),
                'sizes' => self::sizes($design),
            ];
            if ($withCommit) {
                $slide['template_commit'] = $design->template_commit;
            }
            $slides[] = $slide;
        }
        $caption = $graphic->content['caption'] ?? null;

        return [
            'artifact_id' => $graphic->id,
            'kind' => $graphic->kind,
            'version' => $graphic->version,
            'title' => mb_substr($graphic->title, 0, 200),
            'status' => $graphic->status,
            'caption' => is_string($caption) && $caption !== '' ? mb_substr($caption, 0, 500) : null,
            'created_at' => self::iso($graphic->created_at),
            'decided_at' => self::iso($graphic->decided_at),
            'approval_id' => $graphic->approval_id,
            'slides' => $slides,
        ];
    }

    /**
     * The `design` body of a graphic approval card: the version without Archive-only fields.
     *
     * @return array<string, mixed>
     */
    public static function design(Artifact $graphic): array
    {
        $v = self::version($graphic, false);

        return [
            'artifact_id' => $v['artifact_id'], 'kind' => $v['kind'], 'version' => $v['version'], 'title' => $v['title'], 'caption' => $v['caption'], 'slides' => $v['slides'],
        ];
    }

    /** @return list<array{locale: string, size: string, asset_id: string, width_px: int, height_px: int}> */
    private static function sizes(DesignSpec $design): array
    {
        $newest = [];
        foreach (RenderJob::query()->where('design_spec_id', $design->id)->where('mode', 'compose')->where('status', 'succeeded')->orderBy('created_at')->get() as $job) {
            foreach ($job->outputs as $o) {
                $size = explode('@', (string) $o['size'])[0];
                $newest[$job->locale.'|'.$size] = ['locale' => $job->locale, 'size' => $size, 'asset_id' => (string) $o['asset_id'], 'width_px' => (int) $o['width_px'], 'height_px' => (int) $o['height_px']];
            }
        }

        return array_slice(array_values($newest), 0, self::MAX_SIZES);
    }

    /** @return array{status: string, failed: list<string>} */
    private static function qa(string $artifactId): array
    {
        $rows = QaCheck::query()->where('artifact_version_id', $artifactId)->orderBy('created_at')->get();
        $last = $rows->last();
        if (! $last instanceof QaCheck) {
            return ['status' => 'not_run', 'failed' => []];
        }
        $current = $rows->where('basis_hash', $last->basis_hash);
        $failed = $current->filter(fn (QaCheck $c): bool => ! $c->passed)->pluck('check_key')->values()->all();
        if ($failed !== []) {
            return ['status' => 'fail', 'failed' => array_values(array_map('strval', $failed))];
        }

        return ['status' => $current->pluck('check_key')->unique()->count() >= count(CheckResult::KEYS) ? 'pass' : 'not_run', 'failed' => []];
    }

    private static function iso(?CarbonImmutable $at): ?string
    {
        return $at?->utc()->toIso8601ZuluString('microsecond');
    }
}
