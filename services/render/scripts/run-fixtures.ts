/**
 * Fixture runner for a templates repository commit. For every template (or --template KEY) it
 * renders every locale at every size from template.json, runs the checks (slot text integrity,
 * self-hosted fonts, glyph coverage, no warnings, golden comparison), writes the PNGs and a JSON
 * report to the output directory, and exits 1 on any failure.
 *
 *   npx tsx scripts/run-fixtures.ts <out-dir> [--template KEY] [--commit SHA] [--write-goldens <dir>]
 *
 * `--write-goldens <dir>` writes each render to <dir>/<key>/goldens/<locale>-<size>.png (use the
 * services/templates-seed directory), and only after a visual check of the PNGs in <out-dir>.
 * The golden comparison is skipped while writing (the run then reports golden "missing" failures
 * for new fixtures, which is expected before the first commit of goldens).
 */
import { mkdirSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { listTemplates, runFixtures } from "../src/fixtures.js";
import { Renderer } from "../src/renderer.js";

const here = fileURLToPath(new URL("..", import.meta.url));
const repo = process.env.TEMPLATES_REPO_PATH ?? join(here, "../templates-repo");
const args = process.argv.slice(2);
const out = args[0];
if (!out) throw new Error("usage: run-fixtures.ts <out-dir> [--template KEY] [--commit SHA] [--write-goldens <dir>]");
const flag = (name: string): string | undefined => {
  const i = args.indexOf(name);
  return i >= 0 ? args[i + 1] : undefined;
};
const only = flag("--template");
const goldenDir = flag("--write-goldens");
mkdirSync(out, { recursive: true });

const { commit, templates } = await listTemplates(repo, flag("--commit") ?? "HEAD");
const renderer = new Renderer(repo, 2);
const report: Record<string, unknown>[] = [];
let failed = 0;
try {
  for (const t of templates.filter((x) => !only || x.key === only)) {
    const run = await runFixtures(renderer, repo, t.key, commit);
    for (const [name, png] of run.renders) {
      mkdirSync(join(out, t.key), { recursive: true });
      writeFileSync(join(out, t.key, `${name}.png`), png);
      if (goldenDir) {
        const file = join(goldenDir, t.key, "goldens", `${name}.png`);
        mkdirSync(dirname(file), { recursive: true });
        writeFileSync(file, png);
      }
    }
    const { renders: _renders, ...summary } = run;
    report.push(summary);
    failed += run.total - run.passed;
    console.log(`${t.key}: ${run.passed}/${run.total} ${run.status}`);
    for (const r of run.results.filter((x) => x.status === "fail")) console.log(`  ${r.locale} ${r.size}: ${r.failures.join(" | ")}`);
  }
} finally {
  await renderer.close();
}
writeFileSync(join(out, "fixture-report.json"), `${JSON.stringify({ template_version: commit, generated_at: new Date().toISOString(), templates: report }, null, 2)}\n`);
process.exit(failed ? 1 : 0);
