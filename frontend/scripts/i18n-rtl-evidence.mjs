// RTL audit evidence: renders every route in Sorani (ckb) and Arabic (ar) in Chromium against FIXTURE API answers,
// because no browser sign-in is available here. Every /api/v1 request is answered by Playwright route interception;
// unknown GET endpoints answer an empty list and other methods 404, so pages show their real empty or error state. Nothing is stored.
// Saves screenshots to docs/evidence/phase-8/i18n/. Start Vite first:
//   node node_modules/vite/bin/vite.js --host 127.0.0.1 --port 5201
//   node scripts/i18n-rtl-evidence.mjs http://127.0.0.1:5201 http://127.0.0.1:5201   (app base, office preview base)
import { chromium } from "@playwright/test";
import { mkdirSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const BASE = process.argv[2] ?? "http://127.0.0.1:5201";
const OUT = join(dirname(fileURLToPath(import.meta.url)), "../../docs/evidence/phase-8/i18n");
mkdirSync(OUT, { recursive: true });

const PERMS = ["view-office", "control-ai", "view-costs", "approve-creative", "approve-publish-ads", "manage-clients", "production-dashboards"];
const user = (locale) => ({ id: "u-owner", name: "Owner", email: "owner@orbit.test", locale, role: "owner", permissions: PERMS });

const ROUTES = [
    "/", "/login", "/approvals", "/review", "/runs", "/calendar", "/agents", "/history", "/clients", "/knowledge", "/research",
    "/opportunities", "/occasions", "/strategy", "/creative", "/templates", "/qa", "/archive", "/production", "/videographer",
    "/editor", "/publishing", "/advertising", "/analytics", "/reports", "/lessons", "/integrations", "/costs", "/evals", "/security",
    "/settings", "/no-such-page",
];
const EMPTY = [];
const slug = (r) => (r === "/" ? "command-center" : r.slice(1));

const browser = await chromium.launch({ args: ["--use-angle=swiftshader", "--enable-unsafe-swiftshader"] });
const report = { recorded_at: new Date().toISOString(), label: "Fixture data, not a live session", shots: [] };

for (const locale of ["ckb", "ar"]) {
    for (const route of ROUTES) {
        const context = await browser.newContext({ viewport: { width: 1360, height: 900 }, colorScheme: "dark" });
        await context.addInitScript((l) => window.localStorage.setItem("orbit.locale", l), locale);
        const p = await context.newPage();
        await p.route("**/api/v1/**", async (r) => {
            const url = new URL(r.request().url());
            const key = `${r.request().method()} ${url.pathname.replace("/api/v1", "")}`;
            const json = (data, status = 200) =>
                r.fulfill({ status, contentType: "application/json", body: JSON.stringify({ ok: status < 400, data: status < 400 ? data : null, error: status < 400 ? null : data }) });
            if (key === "GET /auth/me") return json(user(locale));
            if (r.request().method() === "GET") return json(EMPTY);
            return json({ code: "fixture_missing", message: key }, 404);
        });
        await p.goto(`${BASE}${route}`);
        await p.waitForTimeout(700);
        const name = `${slug(route)}-${locale}.png`;
        await p.screenshot({ path: join(OUT, name) });
        const facts = await p.evaluate(() => {
            const de = document.documentElement;
            const wide = document.documentElement.scrollWidth > document.documentElement.clientWidth + 1;
            return { dir: de.dir, lang: de.lang, horizontal_overflow: wide };
        });
        report.shots.push({ route, locale, file: name, ...facts });
        await context.close();
    }
}

// Office overlays in RTL come from the dev-only fixture preview (events from src/office/fixtures.ts).
for (const locale of ["ckb", "ar"]) {
    for (const at of [0, 13]) {
        const context = await browser.newContext({ viewport: { width: 1280, height: 860 }, deviceScaleFactor: 1, colorScheme: "dark" });
        const p = await context.newPage();
        await p.goto(`${BASE}/office-preview.html?at=${at}&locale=${locale}`);
        await p.waitForSelector('[data-testid="office-canvas"][data-canvas="ready"]', { timeout: 30000 });
        await p.waitForTimeout(500);
        const name = `office-overlays-at${at}-${locale}.png`;
        await p.screenshot({ path: join(OUT, name), animations: "disabled" });
        const facts = await p.evaluate(() => ({ dir: document.documentElement.dir, lang: document.documentElement.lang }));
        report.shots.push({ route: `office-preview at=${at}`, locale, file: name, ...facts });
        await context.close();
    }
}

await browser.close();
writeFileSync(join(OUT, "rtl-report.json"), JSON.stringify(report, null, 2) + "\n");
const bad = report.shots.filter((s) => s.dir !== "rtl" || s.horizontal_overflow);
console.log(`${report.shots.length} screenshots; ${bad.length} with wrong dir or horizontal overflow`, JSON.stringify(bad));
