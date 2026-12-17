<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Creative\Domain\DesignSpecContent;
use App\Modules\Creative\Domain\DesignSpecRefused;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Creative\Infrastructure\TemplateVersion;
use App\Modules\Knowledge\Infrastructure\BrandKit;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Knowledge\Infrastructure\ClientFact;
use App\Modules\Workflows\Infrastructure\RunStep;
use Carbon\CarbonImmutable;

/**
 * Turns the content of a freshly written `design_spec` artifact into a `design_specs` row, or refuses the artifact.
 * Runs inside the artifact write transaction under the token's client scope (RLS), so a spec can name only this
 * client's assets and the agency's or this client's templates. The template must have a version whose fixtures all
 * passed; the commit is pinned on the row, so a later template version never changes what this spec renders.
 */
final readonly class RegisterDesignSpec
{
    /**
     * @param  array<string, mixed>  $content
     *
     * @throws DesignSpecRefused
     */
    public function handle(RunStep $step, Artifact $artifact, array $content): DesignSpec
    {
        $spec = DesignSpecContent::parse($content);
        $clientId = (string) $step->client_id;

        // A client's own template shadows an agency template of the same key.
        $templates = Template::query()->where('key', $spec['template_key'])->get();
        $template = $templates->firstWhere('client_id', $clientId) ?? $templates->first();
        if (! $template instanceof Template) {
            throw new DesignSpecRefused('invalid_input', 422, "Invalid design spec: template {$spec['template_key']} does not exist.");
        }
        $versions = TemplateVersion::query()->where('template_id', $template->id)->where('fixture_status', 'pass');
        $version = ($spec['template_version'] === null ? $versions->orderByDesc('version') : $versions->where('commit_sha', $spec['template_version']))->first();
        if (! $version instanceof TemplateVersion) {
            throw new DesignSpecRefused('invalid_input', 422, "Invalid design spec: template {$template->key} has no ".($spec['template_version'] === null ? 'version whose fixtures passed.' : 'passing version at that commit.'));
        }

        $this->checkSlots($template, $spec['locales'], $spec['slots']);
        $allowedSizes = array_map(fn (mixed $s): string => is_array($s) ? ((int) ($s['w'] ?? 0)).'x'.((int) ($s['h'] ?? 0)) : '', (array) ($template->meta['sizes'] ?? []));
        foreach ($spec['sizes'] as $s) {
            if (! in_array("{$s['w']}x{$s['h']}", $allowedSizes, true)) {
                throw new DesignSpecRefused('invalid_input', 422, "Invalid design spec: size {$s['w']}x{$s['h']} is not one of the template's sizes (".implode(', ', $allowedSizes).').');
            }
        }

        $assets = $spec['assets'];
        $imagery = $spec['imagery'];
        if ($assets['product'] === null && $imagery['chosen_asset_id'] !== null) {
            $assets['product'] = $imagery['chosen_asset_id'];
        }
        $this->checkAssets($clientId, $assets, $imagery['candidate_asset_ids']);
        $layout = $spec['layout'] ?? [];
        if ($assets['logo'] !== null && ! isset($layout['logo_position'])) {
            $layout['logo_position'] = 'start';
        }
        if ($assets['product'] !== null) {
            $layout['product_slot'] = true;
        }
        if ($spec['copy_ref'] !== null) {
            $copy = Artifact::query()->whereIn('kind', ['script_package', 'script', 'copy'])->where('status', 'approved')->find($spec['copy_ref']);
            if (! $copy instanceof Artifact || $copy->client_id !== $clientId) {
                throw new DesignSpecRefused('invalid_input', 422, 'Invalid design spec: copy_ref is not an approved script, copy or script package of this client.');
            }
        }

        if ($spec['fact_ids'] !== [] && ClientFact::query()->where('client_id', $clientId)->whereIn('id', $spec['fact_ids'])->count() !== count($spec['fact_ids'])) {
            throw new DesignSpecRefused('invalid_input', 422, 'Invalid design spec: fact_ids must name facts of this client.');
        }

        return DesignSpec::query()->create([
            'client_id' => $clientId, 'run_id' => $step->run_id, 'step_id' => $step->id, 'artifact_id' => $artifact->id,
            'template_id' => $template->id, 'template_version_id' => $version->id, 'template_key' => $template->key, 'template_commit' => $version->commit_sha,
            'brief' => $spec['brief'], 'locales' => $spec['locales'], 'sizes' => $spec['sizes'], 'slots' => $spec['slots'],
            'colors' => $spec['colors'], 'layout' => $layout === [] ? null : $layout, 'assets' => $assets, 'imagery' => $imagery,
            'copy_ref' => $spec['copy_ref'], 'fact_ids' => $spec['fact_ids'], 'created_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * Every locale must fill exactly the slots the template's parameter schema declares (no more, no less).
     *
     * @param  list<string>  $locales
     * @param  array<string, array<string, string>>  $slots
     */
    private function checkSlots(Template $template, array $locales, array $slots): void
    {
        $props = $template->schema['properties'] ?? [];
        $expected = array_values(array_diff(array_keys(is_array($props) ? $props : []), ['colors', 'layout']));
        sort($expected);
        foreach ($locales as $locale) {
            $given = array_keys($slots[$locale] ?? []);
            sort($given);
            if ($given !== $expected) {
                throw new DesignSpecRefused('invalid_input', 422, "Invalid design spec: slots.{$locale} must fill exactly the slots of {$template->key}: ".implode(', ', $expected).'.');
            }
        }
    }

    /**
     * @param  array{logo: string|null, product: string|null}  $assets
     * @param  list<string>  $candidates
     */
    private function checkAssets(string $clientId, array $assets, array $candidates): void
    {
        $ids = array_values(array_unique(array_filter([$assets['logo'], $assets['product'], ...$candidates])));
        if ($ids === []) {
            return;
        }
        $rows = ClientAsset::query()->whereIn('id', $ids)->get()->keyBy(fn (ClientAsset $a): string => (string) $a->getKey());
        $usable = fn (?ClientAsset $a): bool => $a instanceof ClientAsset && $a->getAttribute('client_id') === $clientId
            && (($a->getAttribute('kind') === 'image' && $a->getAttribute('status') === 'approved') || $a->getAttribute('kind') === 'generated_image')
            && in_array($a->getAttribute('mime'), ['image/png', 'image/jpeg', 'image/webp'], true);
        foreach ($ids as $id) {
            if (! $usable($rows->get($id))) {
                throw new DesignSpecRefused('invalid_input', 422, "Invalid design spec: asset {$id} is not an approved image or a generated image of this client.");
            }
        }
        if ($assets['logo'] !== null) {
            $logo = $rows->get($assets['logo']);
            $kit = BrandKit::query()->where('status', 'approved')->orderByDesc('version')->first();
            if (! $logo instanceof ClientAsset || $logo->getAttribute('kind') !== 'image' || ! $kit instanceof BrandKit || ! in_array($assets['logo'], array_map('strtolower', array_map('strval', $kit->logo_asset_ids)), true)) {
                throw new DesignSpecRefused('invalid_input', 422, 'Invalid design spec: the logo must be an approved image listed in the approved brand kit\'s logos.');
            }
            if ($assets['logo'] === $assets['product']) {
                throw new DesignSpecRefused('invalid_input', 422, 'Invalid design spec: the logo and product assets must differ.');
            }
        }
    }
}
