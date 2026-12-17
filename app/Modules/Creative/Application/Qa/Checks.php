<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application\Qa;

use Normalizer;

/**
 * The seven deterministic checks, as pure functions of plain data (no database, no HTTP): the orchestrator gathers the
 * inputs and the render service's pixel measurements, these decide. Each returns pass or fail with evidence, and a
 * check with nothing to measure fails with a reason instead of passing by default (docs/API-CONTRACTS.md "Phase 3 QA").
 *
 * @phpstan-type Out array{size: string, asset_id?: string, width_px?: int, height_px?: int, assets?: list<array<string, mixed>>, layout?: list<array<string, mixed>>}
 * @phpstan-type Job array{a11y_text: list<array{param: string, text: string}>, assets_bound: list<array{key: string, asset_id: string, sha256: string}>, outputs: list<Out>}
 * @phpstan-type Cfg array{color_delta_e: float, min_coverage: array<string, float>, logo_min_correlation: float, logo_max_mad: float, center_tolerance: float, fact_text_min_chars: int, safe_zones: array<string, array<string, int|float>>}
 */
final class Checks
{
    /**
     * The composed output for one size of a job, or null.
     *
     * @param  Job|null  $job
     * @return Out|null
     */
    public static function output(?array $job, int $w, int $h): ?array
    {
        foreach ($job['outputs'] ?? [] as $o) {
            if (explode('@', (string) $o['size'])[0] === "{$w}x{$h}") {
                return $o;
            }
        }

        return null;
    }

    public static function nfc(string $s): string
    {
        $n = Normalizer::normalize($s, Normalizer::FORM_C);

        return $n === false ? $s : $n;
    }

    /**
     * Dimensions: every locale and size has an output file whose decoded size is template size x scale.
     *
     * @param  list<string>  $locales
     * @param  list<array{w: int, h: int}>  $sizes
     * @param  array<string, Job>  $jobs  by locale
     * @param  array<string, array<string, mixed>>  $pixels  measurements by "locale|WxH"
     */
    public static function dimensions(array $locales, array $sizes, int $scale, array $jobs, array $pixels): CheckResult
    {
        $items = [];
        foreach ($locales as $locale) {
            foreach ($sizes as $s) {
                $label = "{$s['w']}x{$s['h']}";
                $item = ['locale' => $locale, 'size' => $label, 'expected' => ['width' => $s['w'] * $scale, 'height' => $s['h'] * $scale]];
                $out = self::output($jobs[$locale] ?? null, $s['w'], $s['h']);
                $m = $pixels["{$locale}|{$label}"]['dimensions'] ?? null;
                if ($out === null) {
                    $items[] = $item + ['passed' => false, 'reason' => 'missing_output', 'message' => "No composed output for {$locale} at {$label}."];
                } elseif (! is_array($m)) {
                    $items[] = $item + ['passed' => false, 'reason' => 'file_unreadable', 'message' => "The stored file for {$locale} at {$label} could not be measured."];
                } else {
                    $ok = (int) $m['width'] === $item['expected']['width'] && (int) $m['height'] === $item['expected']['height'];
                    $items[] = $item + ['passed' => $ok, 'actual' => ['width' => (int) $m['width'], 'height' => (int) $m['height']], 'message' => $ok ? "{$locale} {$label}: {$m['width']}x{$m['height']} as expected." : "{$locale} at {$label} is {$m['width']}x{$m['height']} px, expected {$item['expected']['width']}x{$item['expected']['height']}."];
                }
            }
        }

        return $items === [] ? CheckResult::failed('dimensions', 'The spec has no locale or size to check.') : CheckResult::fromItems('dimensions', $items, count($items).' output(s) have the expected pixel size.');
    }

    /**
     * Logo: the bound logo is an approved brand-kit logo (sha256), sits on the side the layout declares, and its pixels
     * are in the reported box.
     *
     * @param  list<string>  $locales
     * @param  list<array{w: int, h: int}>  $sizes
     * @param  list<string>|null  $kitLogoShas  null when there is no approved brand kit
     * @param  array<string, Job>  $jobs
     * @param  array<string, array<string, mixed>>  $pixels
     * @param  array<string, mixed>|null  $layout
     */
    public static function logo(array $locales, array $sizes, ?string $logoSha, ?array $kitLogoShas, ?array $layout, array $jobs, array $pixels, float $centerTolerance): CheckResult
    {
        if ($kitLogoShas === null) {
            return CheckResult::failed('logo', 'There is no approved brand kit, so the logo cannot be verified (reason: no_approved_brand_kit).');
        }
        if ($kitLogoShas === []) {
            return new CheckResult('logo', true, 'The approved brand kit lists no logo; there is nothing to verify (not applicable).', [['passed' => true, 'not_applicable' => true, 'message' => 'The brand kit lists no logo.']]);
        }
        if ($logoSha === null) {
            return CheckResult::failed('logo', 'The brand kit has a logo but the design spec binds none (reason: no_logo_declared).');
        }
        if (! in_array($logoSha, $kitLogoShas, true)) {
            return CheckResult::failed('logo', 'The bound logo is not one of the approved brand kit logos (sha256 differs).');
        }
        $position = is_string($layout['logo_position'] ?? null) ? $layout['logo_position'] : 'start';
        $items = [];
        foreach ($locales as $locale) {
            $bound = null;
            foreach ($jobs[$locale]['assets_bound'] ?? [] as $b) {
                if ($b['key'] === 'logo') {
                    $bound = $b;
                }
            }
            foreach ($sizes as $s) {
                $label = "{$s['w']}x{$s['h']}";
                $item = ['locale' => $locale, 'size' => $label, 'declared_position' => $position];
                $out = self::output($jobs[$locale] ?? null, $s['w'], $s['h']);
                if ($out === null) {
                    $items[] = $item + ['passed' => false, 'reason' => 'missing_output', 'message' => "No composed output for {$locale} at {$label}."];

                    continue;
                }
                if ($bound === null || $bound['sha256'] !== $logoSha) {
                    $items[] = $item + ['passed' => false, 'reason' => 'logo_hash_mismatch', 'message' => "The logo bound in the {$locale} composition is not the declared logo (sha256 differs)."];

                    continue;
                }
                $box = null;
                foreach ($out['assets'] ?? [] as $a) {
                    if (($a['key'] ?? null) === 'logo') {
                        $box = $a;
                    }
                }
                if ($box === null) {
                    $items[] = $item + ['passed' => false, 'reason' => 'logo_box_unreported', 'message' => "The render did not report where the logo was drawn for {$locale} at {$label}; recompose."];

                    continue;
                }
                $cx = (float) $box['x'] + (float) $box['width'] / 2;
                $inside = (float) $box['x'] >= 0 && (float) $box['y'] >= 0 && (float) $box['x'] + (float) $box['width'] <= $s['w'] + 1 && (float) $box['y'] + (float) $box['height'] <= $s['h'] + 1;
                $rtl = in_array($locale, ['ckb', 'ar'], true);
                $startSide = $rtl ? 'right' : 'left';
                $side = abs($cx - $s['w'] / 2) <= $centerTolerance * $s['w'] ? 'center' : (($cx < $s['w'] / 2) === ! $rtl ? 'start' : 'end');
                $sideOk = $inside && $side === $position;
                $item += ['box' => ['x' => $box['x'], 'y' => $box['y'], 'width' => $box['width'], 'height' => $box['height']], 'side' => $side, 'start_side' => $startSide];
                $px = $pixels["{$locale}|{$label}"]['logo'] ?? null;
                if (! $sideOk) {
                    $items[] = $item + ['passed' => false, 'reason' => 'wrong_position', 'message' => "The {$locale} logo at {$label} sits on the {$side} of the canvas ({$startSide} is the start side); the layout declares {$position}."];

                    continue;
                }
                if (! is_array($px)) {
                    $items[] = $item + ['passed' => false, 'reason' => 'pixels_unmeasured', 'message' => "The logo region of {$locale} at {$label} could not be measured."];

                    continue;
                }
                $ok = (bool) $px['passed'];
                $items[] = $item + [
                    'passed' => $ok, 'reason' => $px['reason'] ?? null, 'correlation' => $px['correlation'], 'mad' => $px['mad'], 'background_hex' => $px['background_hex'],
                    'message' => $ok ? "{$locale} {$label}: logo found in its box (r {$px['correlation']})." : "The {$locale} logo is not visible in its declared box at {$label} (".($px['reason'] ?? 'mismatch').", r {$px['correlation']}, mean difference {$px['mad']}).",
                    'evidence' => ['crop_png_base64' => $px['crop_png_base64'], 'expected_png_base64' => $px['expected_png_base64']],
                ];
            }
        }

        return CheckResult::fromItems('logo', self::keepEvidence($items), count($items).' output(s) show the approved logo at its declared position.');
    }

    /**
     * Copy: the accessibility text dump of each locale equals the spec's slots exactly (after NFC), and every slot is a
     * string of the approved copy.
     *
     * @param  list<string>  $locales
     * @param  array<string, array<string, string>>  $slots
     * @param  array<string, Job>  $jobs
     * @param  array<string, list<string>>|null  $approved  approved strings by locale; null when the spec has no copy_ref
     */
    public static function copy(array $locales, array $slots, array $jobs, ?array $approved): CheckResult
    {
        if ($approved === null) {
            return CheckResult::failed('copy', 'The design spec names no approved copy (copy_ref), so the text cannot be compared with approved copy (reason: no_approved_copy).');
        }
        $items = [];
        foreach ($locales as $locale) {
            $job = $jobs[$locale] ?? null;
            if ($job === null) {
                $items[] = ['locale' => $locale, 'passed' => false, 'reason' => 'no_composition', 'message' => "There is no successful composition for {$locale}."];

                continue;
            }
            $dump = [];
            foreach ($job['a11y_text'] as $row) {
                $dump[$row['param']] = $row['text'];
            }
            foreach ($slots[$locale] ?? [] as $param => $expected) {
                $rendered = $dump[$param] ?? null;
                $item = ['locale' => $locale, 'slot' => $param, 'expected' => mb_substr($expected, 0, 200), 'rendered' => $rendered === null ? null : mb_substr($rendered, 0, 200)];
                if ($rendered === null || self::nfc($rendered) !== self::nfc($expected)) {
                    $items[] = $item + ['passed' => false, 'reason' => 'rendered_text_differs', 'first_difference_at' => $rendered === null ? 0 : self::firstDifference(self::nfc($expected), self::nfc($rendered)),
                        'message' => "The accessibility text of {$locale}/{$param} differs from the spec: ".($rendered === null ? 'the slot is missing from the render' : 'first difference at character '.self::firstDifference(self::nfc($expected), self::nfc($rendered))).'.'];

                    continue;
                }
                $known = array_map(self::nfc(...), $approved[$locale] ?? []);
                if (! in_array(self::nfc(trim($expected)), $known, true)) {
                    $items[] = $item + ['passed' => false, 'reason' => 'not_in_approved_copy', 'message' => "The text of {$locale}/{$param} is not a string of the approved copy."];

                    continue;
                }
                $items[] = $item + ['passed' => true, 'message' => "{$locale}/{$param} equals the approved copy."];
            }
            $extra = array_diff(array_keys($dump), array_keys($slots[$locale] ?? []));
            if ($extra !== []) {
                $items[] = ['locale' => $locale, 'passed' => false, 'reason' => 'extra_rendered_text', 'message' => "The render of {$locale} contains text slots the spec did not set: ".implode(', ', $extra).'.'];
            }
        }

        return $items === [] ? CheckResult::failed('copy', 'The spec has no text to compare.') : CheckResult::fromItems('copy', $items, count($items).' text slot(s) equal the approved copy exactly.');
    }

    /**
     * Brand colour: spec colours match the approved kit within CIEDE2000, and the kit's colours occur in the pixels.
     *
     * @param  array<string, string>|null  $specColors
     * @param  array<string, mixed>|null  $kitColors  null when there is no approved kit
     * @param  array<string, array<string, mixed>>  $pixels
     * @param  list<string>  $outputKeys  "locale|WxH" keys that were measured
     */
    public static function color(?array $specColors, ?array $kitColors, array $pixels, array $outputKeys, float $tolerance): CheckResult
    {
        if ($kitColors === null) {
            return CheckResult::failed('color', 'There is no approved brand kit, so brand colours cannot be verified (reason: no_approved_brand_kit).');
        }
        $items = [];
        foreach (['primary', 'background', 'text', 'muted'] as $name) {
            $kit = $kitColors[$name] ?? null;
            $spec = $specColors[$name] ?? null;
            if (is_string($kit) && is_string($spec) && preg_match('/^#[0-9a-fA-F]{6}$/', $kit) === 1) {
                $d = round(ColorMath::deltaE2000Hex($kit, $spec), 3);
                $items[] = ['kind' => 'spec_vs_kit', 'color' => $name, 'kit' => strtolower($kit), 'spec' => strtolower($spec), 'delta_e' => $d, 'tolerance' => $tolerance, 'passed' => $d <= $tolerance,
                    'message' => $d <= $tolerance ? "Spec {$name} is within the tolerance of the brand colour (delta E {$d})." : "The spec's {$name} colour {$spec} is off brand: delta E {$d} from {$kit} (tolerance {$tolerance})."];
            }
        }
        foreach ($outputKeys as $key) {
            foreach ($pixels[$key]['colors'] ?? [] as $c) {
                $ok = (bool) $c['passed'];
                $items[] = ['kind' => 'pixels', 'output' => $key, 'color' => $c['key'], 'brand' => $c['hex'], 'coverage' => $c['coverage'], 'nearest' => $c['nearest_hex'], 'delta_e' => $c['nearest_delta_e'], 'tolerance' => $tolerance, 'passed' => $ok,
                    'message' => $ok ? "{$key}: brand {$c['key']} {$c['hex']} appears in the render." : "{$key}: brand {$c['key']} {$c['hex']} does not appear in the render (nearest {$c['nearest_hex']}, delta E {$c['nearest_delta_e']})."];
            }
        }

        return $items === [] ? CheckResult::failed('color', 'The approved brand kit declares no colour to check against (reason: no_brand_colors).') : CheckResult::fromItems('color', $items, 'Brand colours match the approved kit and appear in every render (CIEDE2000 within '.$tolerance.').');
    }

    /**
     * Safe zones: every visible slot box and bound asset box is inside the canvas and the safe rectangle.
     *
     * @param  list<string>  $locales
     * @param  list<array{w: int, h: int}>  $sizes
     * @param  array<string, Job>  $jobs
     * @param  array<string, mixed>|null  $templateZones
     * @param  Cfg  $cfg
     */
    public static function safeZone(array $locales, array $sizes, array $jobs, ?array $templateZones, array $cfg): CheckResult
    {
        $items = [];
        foreach ($locales as $locale) {
            foreach ($sizes as $s) {
                $label = "{$s['w']}x{$s['h']}";
                $out = self::output($jobs[$locale] ?? null, $s['w'], $s['h']);
                if ($out === null) {
                    $items[] = ['locale' => $locale, 'size' => $label, 'passed' => false, 'reason' => 'missing_output', 'message' => "No composed output for {$locale} at {$label}."];

                    continue;
                }
                $zone = self::zone($s['w'], $s['h'], $templateZones, $cfg['safe_zones']);
                $boxes = [];
                foreach ($out['layout'] ?? [] as $l) {
                    if (($l['visible'] ?? false) === true) {
                        $boxes[] = ['name' => 'slot '.$l['param'], 'x' => (float) $l['x'], 'y' => (float) $l['y'], 'width' => (float) $l['width'], 'height' => (float) $l['height']];
                    }
                }
                foreach ($out['assets'] ?? [] as $a) {
                    $boxes[] = ['name' => 'asset '.$a['key'], 'x' => (float) $a['x'], 'y' => (float) $a['y'], 'width' => (float) $a['width'], 'height' => (float) $a['height']];
                }
                if ($boxes === []) {
                    $items[] = ['locale' => $locale, 'size' => $label, 'passed' => false, 'reason' => 'no_geometry', 'message' => "The render of {$locale} at {$label} reported no element positions; recompose."];

                    continue;
                }
                $violations = [];
                foreach ($boxes as $b) {
                    $over = max($zone['top'] - $b['y'], $b['y'] + $b['height'] - $zone['bottom'], $zone['left'] - $b['x'], $b['x'] + $b['width'] - $zone['right']);
                    if ($over > 1.0) {
                        $violations[] = ['element' => $b['name'], 'box' => ['x' => round($b['x']), 'y' => round($b['y']), 'width' => round($b['width']), 'height' => round($b['height'])], 'overshoot_px' => round($over, 1)];
                    }
                }
                $source = $zone['source'] ?? null;
                unset($zone['source']);
                $item = ['locale' => $locale, 'size' => $label, 'zone' => array_map(fn (float $v): float => round($v, 1), $zone), 'zone_source' => $source, 'elements' => count($boxes)];
                $items[] = $violations === []
                    ? $item + ['passed' => true, 'message' => "{$locale} {$label}: all ".count($boxes).' elements are inside the safe zone.']
                    : $item + ['passed' => false, 'violations' => $violations, 'message' => "{$locale} {$label}: {$violations[0]['element']} is {$violations[0]['overshoot_px']} px outside the safe zone."];
            }
        }

        return $items === [] ? CheckResult::failed('safe_zone', 'The spec has no size to check.') : CheckResult::fromItems('safe_zone', $items, count($items).' output(s) keep text and logo inside the safe zone.');
    }

    /**
     * The safe rectangle for a canvas, in CSS px: the whole canvas, narrowed by the template's declared `safe_zones`
     * (top/bottom margins at 1920 px height, or a centred crop ratio) or, for a 9:16 canvas, the agency default.
     *
     * @param  array<string, mixed>|null  $template
     * @param  array<string, array<string, int|float>>  $defaults
     * @return array{top: float, bottom: float, left: float, right: float, source?: string}
     */
    public static function zone(int $w, int $h, ?array $template, array $defaults): array
    {
        $zone = ['top' => 0.0, 'bottom' => (float) $h, 'left' => 0.0, 'right' => (float) $w, 'source' => 'canvas'];
        $margins = null;
        if (is_array($template) && isset($template['top_px_at_1920'], $template['bottom_px_at_1920']) && $h >= $w) {
            $margins = [(float) $template['top_px_at_1920'], (float) $template['bottom_px_at_1920']];
            $zone['source'] = 'template';
        } elseif (abs($w / $h - 9 / 16) < 0.01 && isset($defaults['9:16'])) {
            $margins = [(float) $defaults['9:16']['top_px_at_1920'], (float) $defaults['9:16']['bottom_px_at_1920']];
            $zone['source'] = 'agency_default_9_16';
        }
        if ($margins !== null) {
            $zone['top'] = $margins[0] * $h / 1920;
            $zone['bottom'] = $h - $margins[1] * $h / 1920;
        }
        $ratio = is_array($template) && isset($template['grid_crop_ratio_w_h']) ? (float) $template['grid_crop_ratio_w_h'] : 0.0;
        if ($ratio > 0 && $w / $ratio < $h) {
            $crop = $w / $ratio;
            $zone['top'] = max($zone['top'], ($h - $crop) / 2);
            $zone['bottom'] = min($zone['bottom'], ($h + $crop) / 2);
            $zone['source'] = 'template';
        }

        return $zone;
    }

    /**
     * Licence fields on every bound asset (logo, product, chosen imagery).
     *
     * @param  list<array{role: string, id: string, license_type: string|null, license_holder: string|null, license_basis: string|null, license_expires_at: string|null}>  $assets
     */
    public static function license(array $assets, \DateTimeInterface $now): CheckResult
    {
        if ($assets === []) {
            return new CheckResult('license', true, 'No logo, product or imagery asset is bound, so there is no licence to check (not applicable).', [['passed' => true, 'not_applicable' => true, 'message' => 'No asset is bound.']]);
        }
        $items = [];
        foreach ($assets as $a) {
            $missing = array_values(array_filter(['license_type', 'license_holder', 'license_basis'], fn (string $f): bool => trim((string) ($a[$f] ?? '')) === ''));
            $expired = $a['license_expires_at'] !== null && strtotime($a['license_expires_at']) <= $now->getTimestamp();
            $ok = $missing === [] && ! $expired;
            $items[] = ['role' => $a['role'], 'asset_id' => $a['id'], 'license_type' => $a['license_type'], 'license_expires_at' => $a['license_expires_at'], 'missing' => $missing, 'expired' => $expired, 'passed' => $ok,
                'message' => $ok ? "The {$a['role']} asset has its licence fields." : "The {$a['role']} asset {$a['id']} ".($missing !== [] ? 'has no '.implode(', ', $missing) : 'has an expired licence').'.'];
        }

        return CheckResult::fromItems('license', $items, count($items).' asset(s) carry type, holder, basis and a valid term.');
    }

    /**
     * Facts: every referenced fact is approved and current, and no outdated fact's text is in a slot.
     *
     * @param  list<array{id: string, state: string}>  $referenced  state: current|missing|expired|stale|superseded|unapproved|future
     * @param  list<array{id: string, text: string, state: string}>  $outdated  non-current approved facts with a text to look for
     * @param  array<string, array<string, string>>  $slots
     */
    public static function facts(array $referenced, array $outdated, array $slots, int $minChars): CheckResult
    {
        $items = [];
        foreach ($referenced as $r) {
            $ok = $r['state'] === 'current';
            $items[] = ['kind' => 'referenced', 'fact_id' => $r['id'], 'state' => $r['state'], 'passed' => $ok, 'message' => $ok ? "Fact {$r['id']} is approved and current." : "The spec relies on fact {$r['id']}, which is {$r['state']}."];
        }
        foreach ($outdated as $f) {
            $needle = mb_strtolower(self::nfc($f['text']));
            if (mb_strlen($needle) < $minChars) {
                continue;
            }
            foreach ($slots as $locale => $bySlot) {
                foreach ($bySlot as $param => $text) {
                    if (str_contains(mb_strtolower(self::nfc($text)), $needle)) {
                        $items[] = ['kind' => 'text_scan', 'fact_id' => $f['id'], 'state' => $f['state'], 'locale' => $locale, 'slot' => $param, 'passed' => false,
                            'message' => "The text of {$locale}/{$param} contains \"".mb_substr($f['text'], 0, 60)."\" from fact {$f['id']}, which is {$f['state']}."];
                    }
                }
            }
        }
        if ($items === []) {
            return new CheckResult('facts', true, 'The spec references no facts and no outdated fact appears in its text.', [['passed' => true, 'message' => 'No referenced facts; text scan clean.']]);
        }

        return CheckResult::fromItems('facts', $items, count($items).' fact reference(s) are approved and current; no outdated fact text found.');
    }

    /**
     * Approved strings by locale from an approved script, copy or script package: for a package, the variant of that
     * locale; otherwise every string of the content. Lines of multi-line strings count too.
     *
     * @param  array<string, mixed>  $content
     * @param  list<string>  $locales
     * @return array<string, list<string>>
     */
    public static function approvedStrings(array $content, array $locales): array
    {
        $variants = $content['variants'] ?? null;
        $out = [];
        foreach ($locales as $locale) {
            $source = $content;
            if (is_array($variants)) {
                $source = null;
                foreach ($variants as $v) {
                    if (is_array($v) && ($v['locale'] ?? null) === $locale) {
                        $source = $v;
                    }
                }
            }
            $strings = [];
            self::collect($source ?? [], $strings);
            $out[$locale] = array_values(array_unique($strings));
        }

        return $out;
    }

    /**
     * @param  list<string>  $into
     */
    private static function collect(mixed $value, array &$into): void
    {
        if (is_string($value)) {
            $into[] = trim($value);
            if (str_contains($value, "\n")) {
                foreach (preg_split('/\R/u', $value) ?: [] as $line) {
                    $into[] = trim($line);
                }
            }
        } elseif (is_array($value)) {
            foreach ($value as $k => $v) {
                // Identifiers and labels of the package are not copy.
                if (in_array($k, ['locale', 'base_locale', 'script_ref', 'format'], true)) {
                    continue;
                }
                self::collect($v, $into);
            }
        }
    }

    private static function firstDifference(string $a, string $b): int
    {
        $n = min(mb_strlen($a), mb_strlen($b));
        for ($i = 0; $i < $n; $i++) {
            if (mb_substr($a, $i, 1) !== mb_substr($b, $i, 1)) {
                return $i;
            }
        }

        return $n;
    }

    /**
     * Crops are kept for failing items and for the first passing one only, so a row stays small.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function keepEvidence(array $items): array
    {
        $kept = false;
        foreach ($items as $i => $item) {
            if (isset($item['evidence'])) {
                if (($item['passed'] ?? false) === true && $kept) {
                    unset($items[$i]['evidence']);
                }
                $kept = $kept || ($item['passed'] ?? false) === true;
            }
        }

        return $items;
    }
}
