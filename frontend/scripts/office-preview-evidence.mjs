// Renders the dev-only office preview (fixture events, no backend) and saves screenshots and a
// short recording to docs/evidence/phase-1/office_v0/. Start Vite first:
//   node node_modules/vite/bin/vite.js --host 127.0.0.1 --port 5199
//   node scripts/office-preview-evidence.mjs http://127.0.0.1:5199
// The real-backend recording (events fired through the API) comes from e2e/office.spec.ts.
import { chromium } from "@playwright/test";
import { mkdirSync, renameSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const BASE = process.argv[2] ?? "http://127.0.0.1:5199";
const OUT = join(dirname(fileURLToPath(import.meta.url)), "../../docs/evidence/phase-1/office_v0");
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch({ args: ["--use-angle=swiftshader", "--enable-unsafe-swiftshader"] });
const report = { recorded_at: new Date().toISOString(), source: "fixture preview (src/office/fixtures.ts), no backend", shots: [], checks: {} };

async function page(opts = {}) {
    const context = await browser.newContext({ viewport: { width: 1280, height: 860 }, deviceScaleFactor: 2, colorScheme: "dark", ...opts });
    const p = await context.newPage();
    return { context, p };
}

async function ready(p) {
    await p.waitForSelector('[data-testid="office-canvas"][data-canvas="ready"]', { timeout: 30_000 });
}

async function shot(at, name, extra = {}) {
    const { context, p } = await page(extra.context);
    await p.goto(`${BASE}/office-preview.html?at=${at}${extra.query ?? ""}`);
    await ready(p);
    await p.waitForTimeout(300);
    await p.screenshot({ path: join(OUT, name), animations: "disabled" });
    report.shots.push(name);
    const states = await p.$$eval("[data-testid^='office-tag-']", (els) => Object.fromEntries(els.map((e) => [e.dataset.testid.replace("office-tag-", ""), e.dataset.state])));
    await context.close();
    return states;
}

report.checks.idle_states = await shot(0, "office-idle-snapshot.png");
report.checks.mid_run_states = await shot(13, "office-mid-run-approval-blocked.png");
await shot(13, "office-mid-run-ckb-rtl.png", { query: "&locale=ckb" });
await shot(16, "office-run-completed.png");

// Ticker only while a transition is queued; the dossier slide lasts about 400 ms.
{
    const { context, p } = await page();
    await p.goto(`${BASE}/office-preview.html?at=9`);
    await ready(p);
    const idleTransition = await p.getAttribute('[data-testid="office-canvas"]', "data-transition");
    await p.evaluate(() => window.__officePreview.next()); // seq 110 handoff.created
    await p.waitForSelector('[data-testid="office-canvas"][data-transition="handoff:110"]', { timeout: 2000 });
    await p.waitForTimeout(150);
    await p.screenshot({ path: join(OUT, "office-handoff-in-flight.png") });
    report.shots.push("office-handoff-in-flight.png");
    await p.waitForSelector('[data-testid="office-canvas"]:not([data-transition])', { timeout: 3000 });
    report.checks.handoff = { transition_before: idleTransition };
    await context.close();
}

// Timing on its own page: a screenshot taken mid-flight stalls animation frames, so this pass
// takes none. The dossier is shown for about 400 ms and cleared in the frame it hides.
{
    const { context, p } = await page();
    await p.goto(`${BASE}/office-preview.html?at=9`);
    await ready(p);
    await p.evaluate(() => {
        const el = document.querySelector('[data-testid="office-canvas"]');
        window.__handoffMs = null;
        let at = null;
        new MutationObserver(() => {
            const v = el.getAttribute("data-transition");
            if (v && at === null) at = performance.now();
            if (!v && at !== null && window.__handoffMs === null) window.__handoffMs = Math.round(performance.now() - at);
        }).observe(el, { attributes: true, attributeFilter: ["data-transition"] });
    });
    await p.evaluate(() => window.__officePreview.next());
    await p.waitForFunction(() => window.__handoffMs !== null, null, { timeout: 3000 });
    report.checks.handoff.shown_ms = await p.evaluate(() => window.__handoffMs);
    await context.close();
}

// Reduced motion: the handoff is acknowledged at once, no transition is ever shown as playing.
{
    const { context, p } = await page({ reducedMotion: "reduce" });
    await p.goto(`${BASE}/office-preview.html?at=9`);
    await ready(p);
    await p.evaluate(() => window.__officePreview.next());
    await p.waitForTimeout(50);
    report.checks.reduced_motion = {
        transition_attr: await p.getAttribute('[data-testid="office-canvas"]', "data-transition"),
        announcement: await p.textContent('[data-testid="office-announcement"]'),
    };
    await context.close();
}

// A short recording of the whole fixture story, one event per second.
{
    const { context, p } = await page({ recordVideo: { dir: OUT, size: { width: 1280, height: 860 } }, deviceScaleFactor: 1 });
    await p.goto(`${BASE}/office-preview.html?at=0&play=1100`);
    await ready(p);
    await p.waitForFunction(() => window.__officePreview?.remaining() === 0, null, { timeout: 40_000 });
    await p.waitForTimeout(1500);
    const video = p.video();
    await context.close();
    const path = await video.path();
    renameSync(path, join(OUT, "office-fixture-recording.webm"));
    report.recording = "office-fixture-recording.webm";
}

await browser.close();
writeFileSync(join(OUT, "preview-report.json"), `${JSON.stringify(report, null, 2)}\n`);
console.log(JSON.stringify(report, null, 2));
