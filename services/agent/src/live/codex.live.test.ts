import { execFileSync } from "node:child_process";
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";
import { createSdkCodex, SdkCodexRunner } from "../codex/codexRunner.js";
import { CodexTaskRequestSchema } from "../codex/contracts.js";
import { createLogger } from "../log.js";
import { CodexWorker } from "../codex/worker.js";

// @live proofs for p0.codex_proof and p3.codex_studio: the real Codex SDK through the real worker, on a
// throwaway clone of services/templates-repo (the real repository is never touched).
//   - repair: an injected defect (physical margin that overlaps text in RTL) with a screenshot rendered
//     by the real fixture renderer; expects a changed file inside the template only.
//   - build: the starter template of a brand kit; expects every template file under its own folder.
// Gated by ORBIT_LIVE_TESTS=1, CODEX_API_KEY and ORBIT_BILLABLE_OPENAI_ENABLED=true. Skipped otherwise.
//
//   ORBIT_LIVE_TESTS=1 CODEX_API_KEY=... ORBIT_BILLABLE_OPENAI_ENABLED=true npm run proofs -- src/live/codex.live.test.ts
//
// Not yet run: no CODEX_API_KEY exists (docs/LIMITATIONS.md). Laravel's merge and fixture steps are
// covered by Pest; this file proves the Codex half.

const key = process.env["CODEX_API_KEY"]?.trim() || null;
const live = process.env["ORBIT_LIVE_TESTS"] === "1" && key !== null && process.env["ORBIT_BILLABLE_OPENAI_ENABLED"] === "true";
const repoPath = fileURLToPath(new URL("../../../templates-repo", import.meta.url));
const renderSrc = fileURLToPath(new URL("../../../render/src/", import.meta.url));

const git = (cwd: string, ...a: string[]): string =>
  execFileSync("git", ["-c", "user.name=live", "-c", "user.email=live@test", "-c", "commit.gpgsign=false", ...a], {
    cwd,
    encoding: "utf8",
  }).trim();

function cloneWithWorktree(taskId: string): { clone: string; wt: string; base: string; cleanup: () => void } {
  const dir = mkdtempSync(join(tmpdir(), "codex-live-"));
  const clone = join(dir, "templates-repo");
  git(dir, "clone", "-q", repoPath, clone);
  const base = git(clone, "rev-parse", "HEAD");
  mkdirSync(join(clone, ".worktrees"));
  git(clone, "worktree", "add", "-q", "-b", `task/${taskId}`, join(clone, ".worktrees", taskId), base);
  return { clone, wt: join(clone, ".worktrees", taskId), base, cleanup: () => rmSync(dir, { recursive: true, force: true }) };
}

function liveWorker(clone: string, inputRoot: string, state: string): CodexWorker {
  const config = { model: process.env["CODEX_MODEL"] || undefined, reasoningEffort: "medium" as const };
  const runner = new SdkCodexRunner(config, createSdkCodex(key ?? "", join(state, "home"), process.env["PATH"] ?? ""));
  return new CodexWorker({
    runner,
    log: createLogger(),
    repoRoot: clone,
    inputRoot,
    resultsDir: join(state, "results"),
    maxThreads: 1,
    deadlineMs: 20 * 60_000,
  });
}

type RepairCase = { id: string; css: string; finding: Record<string, string>; shot: string; mustNotContain?: string };

/** Injects a defect into a clone of feed_post_v1, renders it with the real fixture renderer, and asks Codex to repair it. */
async function repairCase(c: RepairCase): Promise<void> {
  const { clone, wt, cleanup } = cloneWithWorktree(c.id);
  const state = mkdtempSync(join(tmpdir(), "codex-live-state-"));
  const inputs = join(state, "inputs");
  mkdirSync(inputs);
  try {
    const cssPath = join(clone, "templates/feed_post_v1/template.css");
    writeFileSync(cssPath, `${readFileSync(cssPath, "utf8")}${c.css}`);
    git(clone, "add", "-A");
    git(clone, "commit", "-q", "-m", "inject defect");
    const broken = git(clone, "rev-parse", "HEAD");
    git(clone, "worktree", "remove", "--force", wt);
    git(clone, "branch", "-D", `task/${c.id}`);
    git(clone, "worktree", "add", "-q", "-b", `task/${c.id}`, join(clone, ".worktrees", c.id), broken);
    const { Renderer } = (await import(`${renderSrc}renderer.js`)) as {
      Renderer: new (repo: string, scale: number) => { close(): Promise<void> };
    };
    const { runFixtures } = (await import(`${renderSrc}fixtures.js`)) as {
      runFixtures: (r: unknown, repo: string, key: string, commit: string) => Promise<{ renders: Map<string, Buffer> }>;
    };
    const renderer = new Renderer(clone, 2);
    const run = await runFixtures(renderer, clone, "feed_post_v1", broken).finally(() => renderer.close());
    const shot = run.renders.get(c.shot);
    expect(shot).toBeDefined();
    writeFileSync(join(inputs, "defect.png"), shot ?? Buffer.alloc(0));
    const body = CodexTaskRequestSchema.parse({
      task_id: c.id,
      kind: "repair",
      template_key: "feed_post_v1",
      base_commit: broken,
      workdir: `.worktrees/${c.id}`,
      spec: {
        template_key: "feed_post_v1",
        template_kind: "feed_post",
        languages: ["ckb", "ar", "en"],
        sizes: [[1080, 1080]],
        brand_kit: null,
        finding: c.finding,
      },
      screenshot_path: join(inputs, "defect.png"),
    });
    const a = await liveWorker(clone, inputs, state).handle(c.id, body);
    const res = a.body as { data: { status: string; usage: { input_tokens: number } | null; output: unknown } };
    expect(res.data.status).toBe("completed");
    expect(res.data.usage?.input_tokens).toBeGreaterThan(0);
    const worktree = join(clone, ".worktrees", c.id);
    const changed = git(worktree, "status", "--porcelain")
      .split("\n")
      .filter(Boolean)
      .map((l) => l.slice(3));
    expect(changed.length).toBeGreaterThan(0);
    for (const f of changed) expect(f.startsWith("templates/feed_post_v1/")).toBe(true);
    if (c.mustNotContain)
      expect(readFileSync(join(worktree, "templates/feed_post_v1/template.css"), "utf8")).not.toContain(c.mustNotContain);
  } finally {
    cleanup();
    rmSync(state, { recursive: true, force: true });
  }
}

const brandKit = {
  colors: { primary: "#0b6e4f", accent: "#f2a900", background: "#fffaf0", text: "#1b1b1b" },
  typography: { headline: "Vazirmatn", body: "Inter" },
  tone: "warm, confident, family friendly",
  languages: ["ckb", "ar", "en"] as ("ckb" | "ar" | "en")[],
  restrictions: ["no photos of people in the template itself"],
  disclaimers: [],
};

describe.skipIf(!live)("Codex worker live", () => {
  it(
    "builds a starter template from a brand kit",
    async () => {
      const id = "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa";
      const { clone, wt, base, cleanup } = cloneWithWorktree(id);
      const state = mkdtempSync(join(tmpdir(), "codex-live-state-"));
      try {
        const body = CodexTaskRequestSchema.parse({
          task_id: id,
          kind: "build",
          template_key: "live_brand_feed_v1",
          base_commit: base,
          workdir: `.worktrees/${id}`,
          spec: {
            template_key: "live_brand_feed_v1",
            template_kind: "feed_post",
            languages: ["ckb", "ar", "en"],
            sizes: [
              [1080, 1080],
              [1080, 1350],
            ],
            brand_kit: brandKit,
          },
        });
        const a = await liveWorker(clone, state, state).handle(id, body);
        const res = a.body as {
          ok: boolean;
          data: { status: string; usage: { input_tokens: number } | null; output: { files_changed: string[] } | null };
        };
        expect(a.status).toBe(200);
        expect(res.data.status).toBe("completed");
        expect(res.data.usage?.input_tokens).toBeGreaterThan(0);
        const changed = git(wt, "status", "--porcelain", "-uall")
          .split("\n")
          .filter(Boolean)
          .map((l) => l.slice(3));
        expect(changed.length).toBeGreaterThan(0);
        for (const f of changed) expect(f.startsWith("templates/live_brand_feed_v1/")).toBe(true);
        for (const f of ["template.html", "template.css", "params.schema.json", "template.json"])
          expect(existsSync(join(wt, "templates/live_brand_feed_v1", f))).toBe(true);
      } finally {
        cleanup();
        rmSync(state, { recursive: true, force: true });
      }
    },
    25 * 60_000,
  );

  it(
    "repairs an injected overlap defect from a screenshot (p3.codex_studio)",
    () =>
      repairCase({
        id: "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb",
        css: '\n[data-param="headline"]{position:absolute;inset-block-start:80px;inset-inline-start:0}\n[data-param="body"]{position:absolute;inset-block-start:90px;inset-inline-start:0}\n',
        finding: { summary: "The headline and the body text overlap.", locale: "en", size: "1080x1080", severity: "high" },
        shot: "en-1080x1080",
      }),
    25 * 60_000,
  );

  it(
    "repairs a deliberately broken direction handling (p0.codex_proof)",
    () =>
      repairCase({
        id: "cccccccc-cccc-4ccc-8ccc-cccccccccccc",
        css: '\n[data-param="headline"],[data-param="body"],[data-param="cta"],[data-param="brand"]{direction:ltr !important;text-align:left !important;unicode-bidi:normal !important}\n',
        finding: {
          summary: "Kurdish and Arabic text ignores the slot's dir=rtl: it is aligned and ordered left-to-right.",
          locale: "ckb",
          size: "1080x1080",
          severity: "high",
        },
        shot: "ckb-1080x1080",
        mustNotContain: "direction:ltr",
      }),
    25 * 60_000,
  );
});

describe.skipIf(live)("Codex worker live (skipped)", () => {
  it("is skipped without ORBIT_LIVE_TESTS=1, CODEX_API_KEY and ORBIT_BILLABLE_OPENAI_ENABLED=true", () => {
    expect(live).toBe(false);
  });
});
