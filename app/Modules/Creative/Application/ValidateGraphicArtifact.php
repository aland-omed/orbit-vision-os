<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Creative\Domain\DesignSpecRefused;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\RenderJob;
use App\Modules\Workflows\Infrastructure\RunStep;

/**
 * A `graphic` or `carousel` artifact is a claim that finished graphics exist: its content names the design specs
 * (artifact ids) it shows, and each of them must belong to this run and have at least one successful full-size
 * composition. A graphic without a render is refused, so an approval can never be asked for imagery that was not made.
 */
final readonly class ValidateGraphicArtifact
{
    /**
     * @param  array<string, mixed>  $content
     *
     * @throws DesignSpecRefused
     */
    public function handle(RunStep $step, string $kind, array $content): void
    {
        $unknown = array_diff(array_keys($content), ['design_spec_artifact_ids', 'caption', 'notes']);
        $ids = $content['design_spec_artifact_ids'] ?? null;
        if ($unknown !== [] || ! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > 12 || count(array_unique($ids)) !== count($ids)
            || array_filter($ids, fn (mixed $i): bool => ! is_string($i) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $i) !== 1) !== []) {
            throw new DesignSpecRefused('invalid_input', 422, "Invalid {$kind}: content is {design_spec_artifact_ids (1 to 12 distinct artifact ids), caption?, notes?}.");
        }
        foreach (['caption' => 2200, 'notes' => 1000] as $field => $max) {
            if (isset($content[$field]) && (! is_string($content[$field]) || mb_strlen($content[$field]) > $max)) {
                throw new DesignSpecRefused('invalid_input', 422, "Invalid {$kind}: {$field} must be text of at most {$max} characters.");
            }
        }
        if ($kind === 'carousel' && count($ids) < 2) {
            throw new DesignSpecRefused('invalid_input', 422, 'Invalid carousel: a carousel names a cover and at least one slide (two or more design specs).');
        }
        foreach ($ids as $artifactId) {
            $spec = DesignSpec::query()->where('artifact_id', strtolower($artifactId))->first();
            if (! $spec instanceof DesignSpec || $spec->run_id !== $step->run_id) {
                throw new DesignSpecRefused('invalid_input', 422, "Invalid {$kind}: {$artifactId} is not a design spec of this run.");
            }
            if (! RenderJob::query()->where('design_spec_id', $spec->id)->where('mode', 'compose')->where('status', 'succeeded')->exists()) {
                throw new DesignSpecRefused('invalid_input', 422, "Invalid {$kind}: design spec {$artifactId} has no successful composition; run render_compose first.");
            }
        }
    }
}
