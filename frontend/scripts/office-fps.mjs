// p8.perf: frame-rate profile of the office stage using the dev-only fixture preview (no backend).
// HEADLESS Chromium, software compositing: a regression guard for the render loop, not a measure of a
// real display. Run with the dev server up:  node scripts/office-fps.mjs <out.json> [base] [seconds]
import { writeFileSync } from "node:fs";
import { chromium } from "@playwright/test";

const [out, baseArg, secondsArg] = process.argv.slice(2);
const BASE = baseArg ?? "http://127.0.0.1:5199";
const SECONDS = Number(secondsArg ?? 10);
if (!out) {
    console.error("usage: node scripts/office-fps.mjs <out.json> [base] [seconds]");
    process.exit(2);
}

const scenarios = {
    snapshot_only_idle: "/office-preview.html",
    all_roles_working: "/office-preview.html?busy=1",
    scripted_events_animating: "/office-preview.html?at=2&play=500",
    p5_script_animating: "/office-preview.html?script=p5&play=500",
};

// OFFICE_FPS_GPU=1 asks headless Chromium for hardware WebGL through ANGLE/Metal instead of SwiftShader software rendering.
const GPU = process.env.OFFICE_FPS_GPU === "1";
const browser = await chromium.launch({
    headless: true,
    args: GPU ? ["--use-angle=metal", "--enable-gpu", "--ignore-gpu-blocklist", "--enable-unsafe-swiftshader=false"] : [],
});
const result = {
    measured_at: new Date().toISOString(),
    mode: `headless chromium, ${GPU ? "hardware WebGL via ANGLE/Metal requested" : "default software WebGL"}, viewport 1440x900, fixture preview (not live data)`,
    browser: browser.version(),
    seconds: SECONDS,
    scenarios: {},
};
for (const [name, path] of Object.entries(scenarios)) {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.goto(BASE + path, { waitUntil: "networkidle" });
    await page.waitForSelector("canvas", { timeout: 20000 });
    await page.waitForTimeout(2000);
    // Main-thread cost over the window (CDP Performance metrics): separates JavaScript and layout from raster/GPU time.
    const cdp = await page.context().newCDPSession(page);
    await cdp.send("Performance.enable");
    const metric = async () => Object.fromEntries((await cdp.send("Performance.getMetrics")).metrics.map((m) => [m.name, m.value]));
    const before = await metric();
    const stats = await page.evaluate(
        (ms) =>
            new Promise((resolve) => {
                const deltas = [];
                let last = performance.now();
                const start = last;
                const tick = (now) => {
                    deltas.push(now - last);
                    last = now;
                    if (now - start < ms) requestAnimationFrame(tick);
                    else {
                        const sorted = [...deltas].sort((a, b) => a - b);
                        const q = (p) => sorted[Math.min(sorted.length - 1, Math.ceil(p * sorted.length) - 1)];
                        const total = deltas.reduce((a, b) => a + b, 0);
                        resolve({
                            frames: deltas.length,
                            avg_fps: +((deltas.length / total) * 1000).toFixed(2),
                            frame_ms_p50: +q(0.5).toFixed(2),
                            frame_ms_p95: +q(0.95).toFixed(2),
                            frame_ms_p99: +q(0.99).toFixed(2),
                            frame_ms_max: +sorted.at(-1).toFixed(2),
                            frames_over_20ms: deltas.filter((d) => d > 20).length,
                        });
                    }
                };
                requestAnimationFrame(tick);
            }),
        SECONDS * 1000,
    );
    const after = await metric();
    const busy = (k) => +(((after[k] - before[k]) / SECONDS) * 100).toFixed(1);
    stats.main_thread_percent = { script: busy("ScriptDuration"), layout: busy("LayoutDuration"), style_recalc: busy("RecalcStyleDuration"), all_tasks: busy("TaskDuration") };
    result.scenarios[name] = stats;
    console.log(name, JSON.stringify(stats));
    await page.close();
}
await browser.close();
writeFileSync(out, JSON.stringify(result, null, 2) + "\n");
