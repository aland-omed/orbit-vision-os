/**
 * Phase 0 render proof (p0.render_proof). Renders feed_post_v1 with the ckb, ar, en and mixed
 * fixtures at 1080x1080 scale 2 from the templates repository HEAD, then checks:
 *   - the six Kurdish letters are in every Arabic-script font's cmap,
 *   - every fixture character is covered by the fonts the template asks for,
 *   - the rendered text of each slot equals the input after NFC normalization,
 *   - Chromium drew every slot with self-hosted (custom) fonts only.
 * Writes PNGs and a JSON report to the output directory. `--update-golden` also refreshes
 * fixtures/golden/. Exit code 1 if any check fails.
 *
 *   npx tsx scripts/render-proof.ts <out-dir> [--update-golden]
 */
import { execFileSync } from "node:child_process";
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { RenderRequestSchema } from "../src/contracts.js";
import { FONT_FACES, coverage, kurdishCmapReport } from "../src/fonts.js";
import { Renderer } from "../src/renderer.js";

const here = fileURLToPath(new URL("..", import.meta.url));
const repo = process.env.TEMPLATES_REPO_PATH ?? join(here, "../templates-repo");
const out = process.argv[2];
if (!out) throw new Error("usage: render-proof.ts <out-dir> [--update-golden]");
const updateGolden = process.argv.includes("--update-golden");
mkdirSync(out, { recursive: true });

const commit = execFileSync("git", ["-C", repo, "rev-parse", "HEAD"]).toString().trim();
const renderer = new Renderer(repo, 2);
const failures: string[] = [];
const report: Record<string, unknown> = { template_key: "feed_post_v1", template_version: commit, generated_at: new Date().toISOString() };

const cmap = kurdishCmapReport();
report.kurdish_cmap = cmap;
for (const row of cmap.filter((r) => r.family !== "Inter")) {
  for (const l of row.letters.filter((x) => !x.glyph)) failures.push(`${row.family} lacks ${l.char} ${l.codePoint}`);
}

const fixtures: Record<string, unknown>[] = [];
const pngs = new Map<string, Buffer>();
try {
  report.chromium = await renderer.chromiumVersion();
  for (const name of ["ckb", "ar", "en", "mixed"]) {
    const fixture = JSON.parse(readFileSync(join(here, "fixtures", `${name}.json`), "utf8")) as {
      locale: string;
      dir: string;
      params: Record<string, { text: string; lang: string; dir: string }>;
    };
    const req = RenderRequestSchema.parse({
      template_key: "feed_post_v1",
      template_version: commit,
      params: fixture.params,
      sizes: [{ w: 1080, h: 1080, scale: 2 }],
      locale: fixture.locale,
      dir: fixture.dir,
    });
    const res = await renderer.render(req);
    const output = res.outputs[0];
    if (!output) throw new Error(`${name}: no output`);
    const png = Buffer.from(output.png_base64, "base64");
    writeFileSync(join(out, `feed_post_v1-${name}-1080x1080@2.png`), png);
    pngs.set(name, png);

    const equality = res.a11y_text.map(({ param, text }) => {
      const expected = fixture.params[param]?.text.normalize("NFC") ?? "";
      const equal = text.normalize("NFC") === expected;
      if (!equal) failures.push(`${name}.${param}: rendered text differs from input`);
      return { param, equal, expected, rendered: text };
    });
    for (const w of res.warnings) failures.push(`${name}: ${w}`);
    for (const slot of res.fonts_used) {
      for (const f of slot.fonts.filter((x) => !x.custom)) failures.push(`${name}.${slot.param}: drawn with system font ${f.family}`);
    }
    for (const [param, slot] of Object.entries(fixture.params)) {
      const families = slot.dir === "rtl" ? ["Vazirmatn"] : ["Inter"];
      for (const row of coverage(slot.text, families)) {
        if (row.missing.length) failures.push(`${name}.${param}: ${row.family} misses ${row.missing.join(" ")}`);
      }
    }
    fixtures.push({ fixture: name, size: output.size, width_px: output.width_px, height_px: output.height_px, a11y_equality: equality, fonts_used: res.fonts_used, layout: res.layout, warnings: res.warnings });
  }
} finally {
  await renderer.close();
}

// Goldens are refreshed only from a fully passing run (and after a visual check of the PNGs).
if (updateGolden && failures.length === 0) {
  mkdirSync(join(here, "fixtures/golden"), { recursive: true });
  for (const [name, png] of pngs) writeFileSync(join(here, "fixtures/golden", `feed_post_v1-${name}.png`), png);
}
report.goldens_updated = updateGolden && failures.length === 0;
report.fixtures = fixtures;
report.fonts = FONT_FACES.map((f) => f.file);
report.failures = failures;
writeFileSync(join(out, "render-proof.json"), `${JSON.stringify(report, null, 2)}\n`);
console.log(JSON.stringify({ template_version: commit, fixtures: fixtures.length, failures }, null, 2));
process.exit(failures.length ? 1 : 0);
