// Usage (from frontend/): npx vite-node scripts/i18n-coverage.ts [outDir]
import { mkdirSync, writeFileSync } from "node:fs";
import { coverageReport } from "../src/i18n/coverage";

const out = process.argv[2] ?? "../docs/evidence/phase-8/i18n";
mkdirSync(out, { recursive: true });
const r = coverageReport();
writeFileSync(`${out}/coverage.json`, JSON.stringify(r, null, 2) + "\n");
const row = (l: "ckb" | "ar") => {
    const c = r.locales[l];
    return `| ${l} | ${c.translated}/${c.total} | ${c.percent}% | ${c.missing.length} | ${c.empty.length} | ${c.identical.length} | ${c.placeholderMismatch.length} |`;
};
writeFileSync(
    `${out}/coverage.md`,
    `# Translation coverage\n\nSource: frontend/src/i18n/en.ts (${r.keys} keys). A key counts as translated when present, non-empty, placeholders match, and not identical to English (brand names and letterless values allowlisted).\n\n| Locale | Translated | Coverage | Missing | Empty | Identical | Placeholder mismatch |\n|---|---|---|---|---|---|---|\n${row("ckb")}\n${row("ar")}\n\nTranslations need native-speaker review (see docs/LIMITATIONS.md).\n`,
);
console.log(
    JSON.stringify({ ckb: r.locales.ckb.percent, ar: r.locales.ar.percent }),
);
