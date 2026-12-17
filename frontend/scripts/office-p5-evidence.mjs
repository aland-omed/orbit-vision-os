// Phase 5 evidence from the fixture preview (no backend): screenshots at 1x and 2x, a recording of
// the movement script with anchor assertions, and a performance trace. Start Vite first:
//   node node_modules/vite/bin/vite.js --host 127.0.0.1 --port 5199
//   node scripts/office-p5-evidence.mjs http://127.0.0.1:5199
import { chromium } from "@playwright/test";
import { mkdirSync, readdirSync, renameSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const BASE = process.argv[2] ?? "http://127.0.0.1:5199";
const ROOT = join(dirname(fileURLToPath(import.meta.url)), "../../docs/evidence/phase-5");
const ART = join(ROOT, "art"), MOVE = join(ROOT, "movement"), POL = join(ROOT, "polish");
for (const d of [ART, MOVE, POL, join(ROOT, "flow_replay")]) mkdirSync(d, { recursive: true });
const args = ["--use-angle=swiftshader", "--enable-unsafe-swiftshader"];
const browser = await chromium.launch({ args });
const report = { recorded_at: new Date().toISOString(), source: "Fixture preview, not live data (src/office/fixtures.ts)", checks: {} };
const ready = (p) => p.waitForSelector('[data-testid="office-canvas"][data-canvas="ready"]', { timeout: 30_000 });

async function shot(name, query, scale, dir = ART, opts = {}) {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 860 }, deviceScaleFactor: scale, colorScheme: "dark", ...opts });
    const p = await ctx.newPage();
    await p.goto(`${BASE}/office-preview.html?${query}`);
    await ready(p);
    await p.waitForTimeout(1200);
    await p.screenshot({ path: join(dir, name) });
    await ctx.close();
}
await shot("floor-idle-1x.png", "script=p5&at=0", 1);
await shot("floor-idle-2x.png", "script=p5&at=0", 2);
await shot("floor-review-blocked-1x.png", "script=p5&at=9", 1);
await shot("floor-review-blocked-2x.png", "script=p5&at=9", 2);
await shot("floor-all-working-2x.png", "script=p5&at=10&busy=1", 2);
await shot("floor-celebrated-complete-2x.png", "script=p5&at=14", 2);
await shot("floor-ckb-rtl.png", "script=p5&at=9&locale=ckb", 1, POL);
await shot("floor-ar-rtl.png", "script=p5&at=9&locale=ar", 1, POL);

// Movement: play the script live, assert anchors and the transition kinds after each event.
{
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 860 }, colorScheme: "dark", recordVideo: { dir: MOVE, size: { width: 1280, height: 860 } } });
    const p = await ctx.newPage();
    await p.goto(`${BASE}/office-preview.html?script=p5&at=0`);
    await ready(p);
    const anchor = (r) => p.getAttribute(`[data-testid="office-stack-${r}"]`, "data-anchor");
    const log = [];
    const settle = async () => { await p.waitForSelector('[data-testid="office-canvas"]:not([data-transition])', { timeout: 6000 }); };
    for (let i = 0; i < 14; i++) {
        const t0 = Date.now();
        await p.evaluate(() => window.__officePreview.next());
        await p.waitForTimeout(80);
        const during = await p.getAttribute('[data-testid="office-canvas"]', "data-transition");
        await settle();
        log.push({ event: i + 1, transition: during, ms: during ? Date.now() - t0 : 0, writer: await anchor("writer"), designer: await anchor("designer") });
        await p.waitForTimeout(250);
    }
    report.checks.movement_log = log;
    report.checks.anchors = {
        writer_at_review_during_review: log[3]?.writer === "review:0",
        writer_back_at_seat_after_review: log[6]?.writer === "seat:writer",
        designer_in_director_office_when_blocked: String(log[8]?.designer).startsWith("director:"),
    };
    await ctx.close();
    const v = readdirSync(MOVE).find((f) => f.endsWith(".webm"));
    if (v) renameSync(join(MOVE, v), join(MOVE, "movement-script.webm"));
}

// Reduced motion: transitions collapse, positions are final at once.
{
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 860 }, reducedMotion: "reduce" });
    const p = await ctx.newPage();
    await p.goto(`${BASE}/office-preview.html?script=p5&at=3`);
    await ready(p);
    const t0 = Date.now();
    await p.evaluate(() => window.__officePreview.next()); // review.requested
    await p.waitForSelector('[data-testid="office-canvas"]:not([data-transition])', { timeout: 3000 });
    report.checks.reduced_motion = {
        collapsed_ms: Date.now() - t0,
        writer_anchor: await p.getAttribute('[data-testid="office-stack-writer"]', "data-anchor"),
        reduced_attr: await p.getAttribute('[data-testid="office-canvas"]', "data-reduced-motion"),
    };
    await ctx.close();
}

// Performance: 11+ roles, 50 events per minute (one every 1.2 s) for 30 s, frame times from rAF, plus a Chromium trace.
{
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 860 }, colorScheme: "dark" });
    const p = await ctx.newPage();
    await p.goto(`${BASE}/office-preview.html?script=p5&at=0&play=1200`);
    await ready(p);
    await p.evaluate(() => {
        window.__frames = [];
        let last = performance.now();
        const loop = (t) => { window.__frames.push(t - last); last = t; requestAnimationFrame(loop); };
        requestAnimationFrame(loop);
    });
    await browser.startTracing(p, { path: join(POL, "office-perf-trace.json"), categories: ["devtools.timeline", "disabled-by-default-devtools.timeline", "v8"] });
    await p.waitForTimeout(18_000);
    await browser.stopTracing();
    const frames = await p.evaluate(() => window.__frames);
    const sorted = [...frames].sort((a, b) => a - b);
    const q = (x) => sorted[Math.floor(sorted.length * x)] ?? 0;
    report.checks.performance = {
        note: "Software WebGL (SwiftShader) on a headless run: an upper bound on cost, not the Mac GPU figure",
        events_played: 14, event_rate_per_min: 50, frames: frames.length,
        p50_ms: +q(0.5).toFixed(2), p95_ms: +q(0.95).toFixed(2), max_ms: +Math.max(...frames).toFixed(1),
        ticker_running_when_idle: await p.evaluate(() => document.querySelector('[data-testid="office-canvas"]').dataset.transition ?? null),
    };
    await ctx.close();
}
writeFileSync(join(ROOT, "movement", "report.json"), JSON.stringify(report, null, 2));
await browser.close();
console.log(JSON.stringify(report.checks, null, 2));
