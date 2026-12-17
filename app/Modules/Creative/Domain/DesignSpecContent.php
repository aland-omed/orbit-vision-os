<?php

declare(strict_types=1);

namespace App\Modules\Creative\Domain;

/**
 * The content of a `design_spec` artifact (docs/API-CONTRACTS.md, "Phase 3 designer"): shape only. Which template,
 * which slots and which assets exist is checked against the database by RegisterDesignSpec.
 *
 * @phpstan-type Spec array{brief: string, template_key: string, template_version: string|null, locales: list<string>, sizes: list<array{w: int, h: int}>, slots: array<string, array<string, string>>, colors: array<string, string>|null, layout: array<string, mixed>|null, assets: array{logo: string|null, product: string|null}, imagery: array{candidate_asset_ids: list<string>, chosen_asset_id: string|null, notes: string|null}, copy_ref: string|null, fact_ids: list<string>}
 */
final class DesignSpecContent
{
    public const LOCALES = ['ckb', 'ar', 'en'];

    public const DIR = ['ckb' => 'rtl', 'ar' => 'rtl', 'en' => 'ltr'];

    private const KEYS = ['brief', 'template_key', 'template_version', 'locales', 'sizes', 'slots', 'colors', 'layout', 'assets', 'imagery', 'copy_ref', 'fact_ids'];

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * @param  array<string, mixed>  $c
     * @return Spec
     *
     * @throws DesignSpecRefused
     */
    public static function parse(array $c): array
    {
        $unknown = array_diff(array_keys($c), self::KEYS);
        if ($unknown !== []) {
            self::fail('unknown field(s): '.implode(', ', array_map('strval', $unknown)));
        }
        $brief = $c['brief'] ?? null;
        if (! is_string($brief) || trim($brief) === '' || mb_strlen($brief) > 1000) {
            self::fail('brief must be a string of 1 to 1000 characters.');
        }
        $key = $c['template_key'] ?? null;
        if (! is_string($key) || preg_match('/^[a-z0-9_]{1,64}$/', $key) !== 1) {
            self::fail('template_key must match ^[a-z0-9_]+$.');
        }
        $version = $c['template_version'] ?? null;
        if ($version !== null && (! is_string($version) || preg_match('/^[0-9a-f]{40}$/', $version) !== 1)) {
            self::fail('template_version must be a full 40-hex commit id or null (the latest passing version).');
        }
        $locales = $c['locales'] ?? null;
        if (! is_array($locales) || ! array_is_list($locales) || $locales === [] || count($locales) > 3 || count(array_unique($locales)) !== count($locales) || array_diff($locales, self::LOCALES) !== []) {
            self::fail('locales must be 1 to 3 distinct values of ckb, ar, en.');
        }
        $sizes = [];
        $rawSizes = $c['sizes'] ?? null;
        if (! is_array($rawSizes) || ! array_is_list($rawSizes) || $rawSizes === [] || count($rawSizes) > 3) {
            self::fail('sizes must be 1 to 3 objects {w, h}.');
        }
        foreach ($rawSizes as $s) {
            if (! is_array($s) || array_keys($s) !== ['w', 'h'] && array_keys($s) !== ['h', 'w'] || ! is_int($s['w']) || ! is_int($s['h']) || $s['w'] < 64 || $s['h'] < 64 || $s['w'] > 4096 || $s['h'] > 4096) {
                self::fail('each size must be {w, h} integers between 64 and 4096.');
            }
            $sizes[] = ['w' => $s['w'], 'h' => $s['h']];
        }
        if (count(array_unique(array_map(fn (array $s): string => "{$s['w']}x{$s['h']}", $sizes))) !== count($sizes)) {
            self::fail('sizes must be distinct.');
        }
        $slots = $c['slots'] ?? null;
        if (! is_array($slots) || array_keys($slots) === [] || array_diff(array_keys($slots), $locales) !== [] || array_diff($locales, array_keys($slots)) !== []) {
            self::fail('slots must have exactly one entry per locale in locales.');
        }
        $cleanSlots = [];
        foreach ($slots as $locale => $texts) {
            if (! is_array($texts) || $texts === []) {
                self::fail("slots.{$locale} must map slot names to text.");
            }
            foreach ($texts as $name => $text) {
                if (! is_string($name) || preg_match('/^[a-z0-9_]{1,40}$/', $name) !== 1 || ! is_string($text) || trim($text) === '' || mb_strlen($text) > 400) {
                    self::fail("slots.{$locale}.{$name} must be text of 1 to 400 characters under a snake_case name.");
                }
                $cleanSlots[(string) $locale][$name] = $text;
            }
        }
        $colors = $c['colors'] ?? null;
        if ($colors !== null) {
            if (! is_array($colors) || $colors === [] || array_diff(array_keys($colors), ['primary', 'background', 'text', 'muted']) !== []) {
                self::fail('colors may hold primary, background, text, muted only.');
            }
            foreach ($colors as $name => $hex) {
                if (! is_string($hex) || preg_match('/^#[0-9a-fA-F]{6}$/', $hex) !== 1) {
                    self::fail("colors.{$name} must be #rrggbb.");
                }
            }
        }
        $layout = $c['layout'] ?? null;
        if ($layout !== null) {
            if (! is_array($layout) || array_diff(array_keys($layout), ['logo_position', 'product_slot']) !== []
                || (isset($layout['logo_position']) && ! in_array($layout['logo_position'], ['start', 'end', 'center'], true))
                || (isset($layout['product_slot']) && ! is_bool($layout['product_slot']))) {
                self::fail('layout may hold logo_position (start, end, center) and product_slot (boolean) only.');
            }
        }
        $assets = $c['assets'] ?? ['logo' => null, 'product' => null];
        if (! is_array($assets) || array_diff(array_keys($assets), ['logo', 'product']) !== []) {
            self::fail('assets may hold logo and product only.');
        }
        foreach (['logo', 'product'] as $slot) {
            $id = $assets[$slot] ?? null;
            if ($id !== null && (! is_string($id) || preg_match(self::UUID, $id) !== 1)) {
                self::fail("assets.{$slot} must be an asset id or null.");
            }
        }
        $imagery = $c['imagery'] ?? ['candidate_asset_ids' => [], 'chosen_asset_id' => null, 'notes' => null];
        if (! is_array($imagery) || array_diff(array_keys($imagery), ['candidate_asset_ids', 'chosen_asset_id', 'notes']) !== []) {
            self::fail('imagery may hold candidate_asset_ids, chosen_asset_id, notes only.');
        }
        $cands = $imagery['candidate_asset_ids'] ?? [];
        if (! is_array($cands) || ! array_is_list($cands) || count($cands) > 12 || array_filter($cands, fn (mixed $x): bool => ! is_string($x) || preg_match(self::UUID, $x) !== 1) !== []) {
            self::fail('imagery.candidate_asset_ids must be at most 12 asset ids.');
        }
        $chosen = $imagery['chosen_asset_id'] ?? null;
        if ($chosen !== null && (! is_string($chosen) || preg_match(self::UUID, $chosen) !== 1 || ! in_array(strtolower($chosen), array_map('strtolower', $cands), true))) {
            self::fail('imagery.chosen_asset_id must be one of the candidates.');
        }
        $notes = $imagery['notes'] ?? null;
        if ($notes !== null && (! is_string($notes) || mb_strlen($notes) > 500)) {
            self::fail('imagery.notes must be at most 500 characters.');
        }
        $copy = $c['copy_ref'] ?? null;
        if ($copy !== null && (! is_string($copy) || preg_match(self::UUID, $copy) !== 1)) {
            self::fail('copy_ref must be the artifact id of the approved copy or null.');
        }
        $factIds = $c['fact_ids'] ?? [];
        if (! is_array($factIds) || ! array_is_list($factIds) || count($factIds) > 20 || count(array_unique($factIds)) !== count($factIds)
            || array_filter($factIds, fn (mixed $i): bool => ! is_string($i) || preg_match(self::UUID, $i) !== 1) !== []) {
            self::fail('fact_ids must be at most 20 distinct fact ids.');
        }

        return [
            'brief' => $brief,
            'template_key' => $key,
            'template_version' => $version,
            'locales' => $locales,
            'sizes' => $sizes,
            'slots' => $cleanSlots,
            'colors' => $colors,
            'layout' => $layout,
            'assets' => ['logo' => isset($assets['logo']) ? strtolower((string) $assets['logo']) : null, 'product' => isset($assets['product']) ? strtolower((string) $assets['product']) : null],
            'imagery' => ['candidate_asset_ids' => array_map('strtolower', $cands), 'chosen_asset_id' => $chosen === null ? null : strtolower($chosen), 'notes' => $notes],
            'copy_ref' => $copy === null ? null : strtolower($copy),
            'fact_ids' => array_map('strtolower', $factIds),
        ];
    }

    private static function fail(string $message): never
    {
        throw new DesignSpecRefused('invalid_input', 422, 'Invalid design spec: '.$message);
    }
}
