import { ar } from "./ar";
import { ckb } from "./ckb";
import { en } from "./en";

/** Keys whose value is intentionally identical to English (brand names, codes, symbols). */
export const IDENTICAL_ALLOWLIST: ReadonlySet<string> = new Set([
    "app.name",
    "ledger.actor.codex",
    "templates.source.codex",
    "int.tiktok.name",
    "int.youtube.name",
    "int.google_ads.name",
    "int.google_trends.name",
]);

export interface LocaleCoverage {
    total: number;
    translated: number;
    percent: number;
    missing: string[];
    empty: string[];
    identical: string[];
    placeholderMismatch: string[];
}

const placeholders = (s: string) =>
    [...s.matchAll(/\{(\w+)\}/g)]
        .map((m) => m[1])
        .sort()
        .join(",");

/** A value with no letters at all (numbers, symbols) may legitimately match English. */
const noLetters = (s: string) => !/\p{L}/u.test(s.replace(/\{\w+\}/g, ""));

export function coverageFor(
    source: Record<string, string>,
    target: Record<string, string>,
): LocaleCoverage {
    const keys = Object.keys(source);
    const r: LocaleCoverage = {
        total: keys.length,
        translated: 0,
        percent: 0,
        missing: [],
        empty: [],
        identical: [],
        placeholderMismatch: [],
    };
    for (const k of keys) {
        const v = target[k];
        if (v === undefined) {
            r.missing.push(k);
            continue;
        }
        if (v.trim() === "") {
            r.empty.push(k);
            continue;
        }
        if (placeholders(v) !== placeholders(source[k] ?? "")) {
            r.placeholderMismatch.push(k);
            continue;
        }
        if (v === (source[k] ?? "") && !IDENTICAL_ALLOWLIST.has(k) && !noLetters(v)) {
            r.identical.push(k);
            continue;
        }
        r.translated++;
    }
    r.percent =
        r.total === 0
            ? 100
            : Math.round((r.translated / r.total) * 10000) / 100;
    return r;
}

export function coverageReport() {
    return {
        generatedFrom: "frontend/src/i18n/en.ts",
        keys: Object.keys(en).length,
        locales: {
            ckb: coverageFor(en, ckb),
            ar: coverageFor(en, ar),
        },
    };
}
