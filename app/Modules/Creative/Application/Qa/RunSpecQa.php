<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application\Qa;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\QaCheck;
use App\Modules\Creative\Infrastructure\RenderJob;
use App\Modules\Creative\Infrastructure\RenderServiceClient;
use App\Modules\Creative\Infrastructure\RenderServiceError;
use App\Modules\Creative\Infrastructure\Template;
use App\Modules\Knowledge\Application\ClientMemory;
use App\Modules\Knowledge\Infrastructure\BrandKit;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Knowledge\Infrastructure\ClientFact;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Runs the seven deterministic checks on one design spec version and its latest successful composition per locale.
 * The inputs are gathered here (database, stored PNGs, the render service's pixel measurements) and judged by the pure
 * {@see Checks}. The rows are append-only and keyed by a basis hash of everything the verdict depends on (render
 * jobs, brand kit, fact states, licence fields, the day), so a repeat returns the stored rows and a change in any input
 * (a fact expiring overnight, a recomposition) produces a fresh run.
 *
 * @phpstan-import-type Job from Checks
 * @phpstan-import-type Cfg from Checks
 */
final readonly class RunSpecQa
{
    public function __construct(private RenderServiceClient $render, private ClientMemory $memory) {}

    /** @throws QaUnavailable */
    public function handle(DesignSpec $spec, string $title = ''): SpecQaReport
    {
        $clientId = $spec->client_id;
        $now = CarbonImmutable::now();
        /** @var Cfg $cfg */
        $cfg = (array) config('orbit.qa');

        $jobs = $this->latestJobs($spec);
        $kit = BrandKit::query()->where('client_id', $clientId)->where('status', 'approved')->orderByDesc('version')->first();
        $assets = $this->boundAssets($spec);
        [$referenced, $outdated] = $this->facts($spec, $now);
        $copy = $spec->copy_ref === null ? null : Artifact::query()->where('client_id', $clientId)->where('status', 'approved')->find($spec->copy_ref);

        $basis = hash('sha256', (string) json_encode([
            'jobs' => array_map(fn (array $j): string => $j['job_id'], $jobs), 'kit' => $kit?->getKey(), 'assets' => $assets,
            'facts' => [$referenced, array_map(fn (array $o): array => [$o['id'], $o['state']], $outdated)], 'copy' => $copy?->getKey(), 'day' => $now->format('Y-m-d'),
        ], JSON_THROW_ON_ERROR));

        $stored = QaCheck::query()->where('artifact_version_id', $spec->artifact_id)->where('basis_hash', $basis)->get()->keyBy('check_key');
        if (count($stored) === count(CheckResult::KEYS)) {
            $cached = [];
            foreach (CheckResult::KEYS as $k) {
                $row = $stored->get($k);
                if ($row instanceof QaCheck) {
                    $cached[] = new CheckResult($k, $row->passed, $row->summary, array_values((array) ($row->detail['items'] ?? [])));
                }
            }

            return new SpecQaReport($spec->artifact_id, $title, $cached, true);
        }

        $template = Template::query()->findOrFail($spec->template_id);
        $scale = max(1, min(3, (int) ($template->meta['scale'] ?? 2)));
        $jobData = array_map(fn (array $j): array => $j['data'], $jobs);
        $pixels = $this->pixels($spec, $jobData, $kit, $scale, $cfg);

        $logoAsset = $spec->assets['logo'] ?? null;
        $logoSha = $logoAsset === null ? null : (ClientAsset::query()->where('client_id', $clientId)->find($logoAsset)?->getAttribute('sha256'));
        $kitLogoShas = $kit === null ? null : array_values(array_map(fn (mixed $sha): string => (string) $sha, ClientAsset::query()->where('client_id', $clientId)->whereIn('id', array_map('strval', $kit->logo_asset_ids))->pluck('sha256')->all()));
        $outputKeys = array_keys($pixels);
        $zones = is_array($template->meta['safe_zones'] ?? null) ? $template->meta['safe_zones'] : null;

        $results = [
            Checks::logo($spec->locales, $spec->sizes, is_string($logoSha) ? $logoSha : null, $kitLogoShas, $spec->layout, $jobData, $pixels, (float) $cfg['center_tolerance']),
            Checks::copy($spec->locales, $spec->slots, $jobData, $copy === null ? null : Checks::approvedStrings((array) $copy->content, $spec->locales)),
            Checks::color($spec->colors, $kit === null ? null : (array) $kit->colors, $pixels, $outputKeys, (float) $cfg['color_delta_e']),
            Checks::safeZone($spec->locales, $spec->sizes, $jobData, $zones, $cfg),
            Checks::dimensions($spec->locales, $spec->sizes, $scale, $jobData, $pixels),
            Checks::license($assets, $now),
            Checks::facts($referenced, $outdated, $spec->slots, (int) $cfg['fact_text_min_chars']),
        ];
        $byKey = [];
        foreach ($results as $r) {
            $byKey[$r->key] = $r;
        }
        $ordered = array_map(fn (string $k): CheckResult => $byKey[$k], CheckResult::KEYS);

        foreach ($ordered as $r) {
            QaCheck::query()->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'client_id' => $clientId, 'run_id' => $spec->run_id, 'artifact_version_id' => $spec->artifact_id, 'check_key' => $r->key, 'basis_hash' => $basis,
                'passed' => $r->passed, 'summary' => $r->summary, 'created_at' => $now->format('Y-m-d H:i:s.u'),
                'detail' => json_encode(['items' => $r->items, 'render_job_ids' => array_map(fn (array $j): string => $j['job_id'], $jobs), 'brand_kit_id' => $kit?->getKey(), 'thresholds' => $cfg], JSON_THROW_ON_ERROR),
            ]);
        }

        return new SpecQaReport($spec->artifact_id, $title, $ordered, false);
    }

    /**
     * The latest successful composition per locale.
     *
     * @return array<string, array{job_id: string, data: Job}>
     */
    private function latestJobs(DesignSpec $spec): array
    {
        $out = [];
        foreach (RenderJob::query()->where('design_spec_id', $spec->id)->where('mode', 'compose')->where('status', 'succeeded')->orderByDesc('created_at')->orderByDesc('id')->get() as $job) {
            if (! isset($out[$job->locale])) {
                $out[$job->locale] = ['job_id' => $job->id, 'data' => ['a11y_text' => $job->a11y_text, 'assets_bound' => $job->assets_bound, 'outputs' => $job->outputs]];
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The logo, product and chosen imagery assets with their licence fields.
     *
     * @return list<array{role: string, id: string, license_type: string|null, license_holder: string|null, license_basis: string|null, license_expires_at: string|null}>
     */
    private function boundAssets(DesignSpec $spec): array
    {
        $roles = ['logo' => $spec->assets['logo'] ?? null, 'product' => $spec->assets['product'] ?? null, 'imagery' => $spec->imagery['chosen_asset_id'] ?? null];
        $seen = [];
        $out = [];
        foreach ($roles as $role => $id) {
            if ($id === null || in_array($id, $seen, true)) {
                continue;
            }
            $seen[] = $id;
            $a = ClientAsset::query()->where('client_id', $spec->client_id)->where('id', $id)->first();
            $expires = $a instanceof ClientAsset ? $a->getAttribute('license_expires_at') : null;
            $out[] = ['role' => $role, 'id' => $id, 'license_type' => $a instanceof ClientAsset ? $a->getAttribute('license_type') : null, 'license_holder' => $a instanceof ClientAsset ? $a->getAttribute('license_holder') : null,
                'license_basis' => $a instanceof ClientAsset ? $a->getAttribute('license_basis') : null, 'license_expires_at' => $expires instanceof \DateTimeInterface ? $expires->format('c') : null];
        }

        return $out;
    }

    /**
     * @return array{0: list<array{id: string, state: string}>, 1: list<array{id: string, text: string, state: string}>}
     */
    private function facts(DesignSpec $spec, CarbonImmutable $now): array
    {
        $current = $this->memory->currentFacts($spec->client_id)->pluck('id')->map(fn (mixed $i): string => (string) $i)->all();
        $stateOf = function (ClientFact $f) use ($current, $now): string {
            return match (true) {
                in_array((string) $f->getKey(), $current, true) => 'current',
                $f->getAttribute('status') !== 'approved' => 'unapproved',
                $f->getAttribute('valid_from')?->greaterThan($now) === true => 'future',
                $f->getAttribute('valid_to')?->lessThanOrEqualTo($now) === true => 'expired',
                $f->getAttribute('checked_at')->lessThan($now->subDays(ClientMemory::STALE_DAYS)) => 'stale',
                default => 'superseded',
            };
        };
        $referenced = [];
        foreach ($spec->fact_ids as $id) {
            $f = ClientFact::query()->where('client_id', $spec->client_id)->find($id);
            $referenced[] = ['id' => $id, 'state' => $f instanceof ClientFact ? $stateOf($f) : 'missing'];
        }
        $currentTexts = [];
        $outdated = [];
        foreach (ClientFact::query()->where('client_id', $spec->client_id)->where('status', 'approved')->orderByDesc('created_at')->limit(300)->get() as $f) {
            $state = $stateOf($f);
            $texts = [];
            self::strings($f->getAttribute('value'), $texts);
            if ($state === 'current') {
                $currentTexts = [...$currentTexts, ...array_map('mb_strtolower', $texts)];
            } elseif (in_array($state, ['expired', 'stale', 'superseded'], true)) {
                foreach ($texts as $t) {
                    $outdated[] = ['id' => (string) $f->getKey(), 'text' => $t, 'state' => $state];
                }
            }
        }
        // A value that is also true today (a successor repeats it) is not an outdated claim.
        $outdated = array_values(array_filter($outdated, fn (array $o): bool => ! in_array(mb_strtolower($o['text']), $currentTexts, true)));

        return [$referenced, $outdated];
    }

    /** @param list<string> $into */
    private static function strings(mixed $value, array &$into): void
    {
        if (is_string($value) && trim($value) !== '') {
            $into[] = trim($value);
        } elseif (is_int($value) || is_float($value)) {
            $into[] = (string) $value;
        } elseif (is_array($value)) {
            foreach ($value as $v) {
                self::strings($v, $into);
            }
        }
    }

    /**
     * Pixel measurements per "locale|WxH". Every output the jobs produced is measured; an unreadable file or an
     * unreachable service is QaUnavailable, never a pass.
     *
     * @param  array<string, Job>  $jobs
     * @param  Cfg  $cfg
     * @return array<string, array<string, mixed>>
     */
    private function pixels(DesignSpec $spec, array $jobs, ?BrandKit $kit, int $scale, array $cfg): array
    {
        $disk = Storage::disk('local');
        $logoBytes = null;
        if (($spec->assets['logo'] ?? null) !== null) {
            $logo = ClientAsset::query()->where('client_id', $spec->client_id)->where('id', $spec->assets['logo'])->first();
            $bytes = $logo instanceof ClientAsset ? $disk->get((string) $logo->getAttribute('storage_key')) : null;
            $logoBytes = $logo instanceof ClientAsset && is_string($bytes) && hash('sha256', $bytes) === $logo->getAttribute('sha256') ? $bytes : null;
        }
        $colors = [];
        foreach (['primary', 'background', 'text'] as $name) {
            $hex = $kit?->colors[$name] ?? null;
            if (is_string($hex) && preg_match('/^#[0-9a-fA-F]{6}$/', $hex) === 1) {
                $colors[] = ['key' => $name, 'hex' => $hex, 'max_delta_e' => (float) $cfg['color_delta_e'], 'min_coverage' => (float) ($cfg['min_coverage'][$name] ?? 0.0002)];
            }
        }
        $out = [];
        foreach ($spec->locales as $locale) {
            foreach ($spec->sizes as $s) {
                $o = Checks::output($jobs[$locale] ?? null, $s['w'], $s['h']);
                if ($o === null || ! isset($o['asset_id'])) {
                    continue;
                }
                $asset = ClientAsset::query()->where('client_id', $spec->client_id)->where('id', $o['asset_id'])->first();
                $png = $asset instanceof ClientAsset ? $disk->get((string) $asset->getAttribute('storage_key')) : null;
                if (! $asset instanceof ClientAsset || ! is_string($png) || hash('sha256', $png) !== $asset->getAttribute('sha256')) {
                    throw new QaUnavailable("The stored render for {$locale} at {$s['w']}x{$s['h']} is missing or does not match its hash.");
                }
                $outScale = (int) (explode('@', $o['size'])[1] ?? $scale);
                $payload = ['image_base64' => base64_encode($png), 'expected' => ['width' => $s['w'] * $scale, 'height' => $s['h'] * $scale], 'colors' => $colors];
                $box = null;
                foreach ($o['assets'] ?? [] as $a) {
                    if (($a['key'] ?? null) === 'logo') {
                        $box = $a;
                    }
                }
                if ($box !== null && $logoBytes !== null) {
                    $payload['logo'] = ['image_base64' => base64_encode($logoBytes), 'min_correlation' => (float) $cfg['logo_min_correlation'], 'max_mad' => (float) $cfg['logo_max_mad'],
                        'box' => ['x' => $box['x'] * $outScale, 'y' => $box['y'] * $outScale, 'width' => $box['width'] * $outScale, 'height' => $box['height'] * $outScale]];
                }
                try {
                    $out["{$locale}|{$s['w']}x{$s['h']}"] = $this->render->qaPixels($payload);
                } catch (RenderServiceError $e) {
                    throw new QaUnavailable('The render service could not measure the pixels: '.$e->getMessage(), 0, $e);
                }
            }
        }

        return $out;
    }
}
